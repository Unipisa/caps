<?php
declare(strict_types=1);

namespace App\Mcp;

use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Cake\Database\Connection;
use DateTimeImmutable;
use League\OAuth2\Server\Entities\{AccessTokenEntityInterface, AuthCodeEntityInterface, ClientEntityInterface, RefreshTokenEntityInterface, ScopeEntityInterface, UserEntityInterface};
use League\OAuth2\Server\Entities\Traits\{AccessTokenTrait, AuthCodeTrait, ClientTrait, EntityTrait, RefreshTokenTrait, ScopeTrait, TokenEntityTrait};
use League\OAuth2\Server\Repositories\{AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface};
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

final class OAuthRepository implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface,
    ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface
{
    public readonly Connection $db;
    private ?string $assertionGrant = null;

    public function __construct(private readonly Configuration $config)
    {
        $this->db = ConnectionManager::get('default');
    }

    public static function isAdmin(?string $id): bool
    {
        if ($id === null || !ctype_digit($id)) {
            return false;
        }
        $user = TableRegistry::getTableLocator()->get('Users')->find()->where(['id' => $id])->first();
        return $user !== null && $user->isAdmin();
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        return $clientIdentifier === $this->config->clientId ? new RegisteredClient($this->config) : null;
    }

    /**
     * League supports confidential client secrets but not private_key_jwt.
     * Authenticate the external assertion first, then use an ephemeral
     * request-local credential for League's unchanged grant validation.
     * The bridge value is never returned, stored, or accepted from HTTP.
     */
    public function authenticateTokenRequest(ServerRequestInterface $request): ServerRequestInterface
    {
        if (!$this->config->usesCimd()) {
            return $request;
        }
        $this->assertionGrant = null;
        (new ChatGptClientAssertion($this->config, $this->db))->authenticate($request);
        $this->assertionGrant = bin2hex(random_bytes(32));
        $params = $request->getParsedBody();
        unset($params['client_assertion'], $params['client_assertion_type']);
        $params['client_secret'] = $this->assertionGrant;
        return $request->withParsedBody($params);
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        if ($clientIdentifier !== $this->config->clientId || $clientSecret === null
            || !in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
            return false;
        }
        if ($this->config->usesCimd()) {
            $valid = $this->assertionGrant !== null && hash_equals($this->assertionGrant, $clientSecret);
            $this->assertionGrant = null;
            return $valid;
        }
        return hash_equals($this->config->secretHash, hash('sha256', $clientSecret));
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        if (!in_array($identifier, $this->config->scopes(), true)) {
            return null;
        }
        $scope = new Scope();
        $scope->setIdentifier($identifier);
        return $scope;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if (!in_array(Configuration::SCOPE, array_map(fn ($s) => $s->getIdentifier(), $scopes), true)) {
            throw OAuthServerException::invalidScope(Configuration::SCOPE);
        }
        if ($userIdentifier !== null && !self::isAdmin($userIdentifier)) {
            throw OAuthServerException::accessDenied();
        }
        return $scopes;
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes,
        ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessToken($this->config);
        $token->setClient($clientEntity);
        if ($userIdentifier !== null) {
            $token->setUserIdentifier($userIdentifier);
        }
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }

    public function getNewAuthCode(): AuthCodeEntityInterface { return new AuthCode(); }
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface { return new RefreshToken(); }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->persist('access', $accessTokenEntity, $accessTokenEntity);
    }
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->persist('code', $authCodeEntity, $authCodeEntity);
    }
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->persist('refresh', $refreshTokenEntity, $refreshTokenEntity->getAccessToken());
    }

    private function persist(string $kind, object $token, object $owner): void
    {
        if (!self::isAdmin($owner->getUserIdentifier())) {
            throw OAuthServerException::accessDenied();
        }
        $this->db->insert('mcp_oauth_grants', [
            'token_hash' => hash('sha256', $token->getIdentifier()), 'kind' => $kind,
            'user_id' => (int)$owner->getUserIdentifier(), 'client_id' => $owner->getClient()->getIdentifier(),
            'resource' => $this->config->resource, 'expires_at' => $token->getExpiryDateTime()->getTimestamp(),
            'revoked' => false,
        ], ['user_id' => 'integer', 'expires_at' => 'biginteger', 'revoked' => 'boolean']);
    }

    private function conditions(string $kind, string $id): array
    {
        return ['token_hash' => hash('sha256', $id), 'kind' => $kind,
            'resource' => $this->config->resource, 'client_id' => $this->config->clientId];
    }

    private function revoke(string $kind, string $id): void
    {
        $this->db->update('mcp_oauth_grants', ['revoked' => true], $this->conditions($kind, $id),
            ['revoked' => 'boolean']);
    }

    private function invalid(string $kind, string $id, bool $consume = false): bool
    {
        $params = $this->conditions($kind, $id) + ['now' => time()];
        $where = 'token_hash = :token_hash AND kind = :kind AND resource = :resource'
            . ' AND client_id = :client_id AND expires_at > :now AND revoked = FALSE';
        $row = $this->db->execute('SELECT user_id FROM mcp_oauth_grants WHERE ' . $where, $params)->fetch('assoc');
        if (!$row || !self::isAdmin((string)$row['user_id'])) {
            return true;
        }

        // Code and refresh-token exchanges run in a transaction. Claim once;
        // failures (including wrong PKCE verifier) roll back the claim.
        return $consume && $this->db->execute(
            'UPDATE mcp_oauth_grants SET revoked = TRUE WHERE ' . $where, $params
        )->rowCount() !== 1;
    }

    public function revokeAccessToken(string $tokenId): void { $this->revoke('access', $tokenId); }
    public function revokeAuthCode(string $codeId): void { $this->revoke('code', $codeId); }
    public function revokeRefreshToken(string $tokenId): void { $this->revoke('refresh', $tokenId); }
    public function isAccessTokenRevoked(string $tokenId): bool { return $this->invalid('access', $tokenId); }
    public function isAuthCodeRevoked(string $codeId): bool { return $this->invalid('code', $codeId, true); }
    public function isRefreshTokenRevoked(string $tokenId): bool { return $this->invalid('refresh', $tokenId, true); }

    public function revokeUser(int $userId): void
    {
        $this->db->update('mcp_oauth_grants', ['revoked' => true], ['user_id' => $userId], [
            'revoked' => 'boolean', 'user_id' => 'integer',
        ]);
    }

    public function prune(): void
    {
        $this->db->execute('DELETE FROM mcp_oauth_grants WHERE expires_at < :now', ['now' => time()]);
    }

    public function user(string $id): UserEntityInterface
    {
        return new OAuthUser($id);
    }
}

final class RegisteredClient implements ClientEntityInterface
{
    use EntityTrait, ClientTrait;
    public function __construct(Configuration $config)
    {
        $this->setIdentifier($config->clientId);
        $this->name = 'ChatGPT';
        $this->redirectUri = $config->redirectUri;
        $this->isConfidential = true;
    }
}
final class OAuthUser implements UserEntityInterface
{
    use EntityTrait;
    public function __construct(string $id) { $this->setIdentifier($id); }
}
final class Scope implements ScopeEntityInterface { use EntityTrait, ScopeTrait; }
final class AuthCode implements AuthCodeEntityInterface { use EntityTrait, TokenEntityTrait, AuthCodeTrait; }
final class RefreshToken implements RefreshTokenEntityInterface { use EntityTrait, RefreshTokenTrait; }
final class AccessToken implements AccessTokenEntityInterface
{
    use EntityTrait, TokenEntityTrait, AccessTokenTrait;
    public function __construct(private readonly Configuration $config) {}
    public function toString(): string
    {
        $this->initJwtConfiguration();
        return $this->jwtConfiguration->builder()
            ->issuedBy($this->config->issuer)->permittedFor($this->config->resource)
            ->identifiedBy($this->getIdentifier())->issuedAt(new DateTimeImmutable())
            ->canOnlyBeUsedAfter(new DateTimeImmutable())->expiresAt($this->getExpiryDateTime())
            ->relatedTo($this->getUserIdentifier())->withClaim('scopes', $this->getScopes())
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey())->toString();
    }
}
