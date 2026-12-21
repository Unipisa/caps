<?php
declare(strict_types=1);

namespace App\Authentication;

use App\Model\Entity\User;
use App\Model\Table\GraphqlTokensTable;
use Authentication\IdentityInterface;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Psr\Http\Message\ServerRequestInterface;

/** Endpoint-scoped access; neither GraphQL bearer becomes a CAPS session. */
final class GraphqlAccess
{
    public static function enabled(): bool
    {
        return Configure::read('Graphql.enabled', getenv('CAPS_GRAPHQL_ENABLED') === 'true') === true;
    }

    /** Resolve the credential to an owner lookup without accepting any other path. */
    private static function tokenOwner(ServerRequestInterface $request): ?array
    {
        if (!self::enabled() || $request->getMethod() !== 'POST'
            || $request->getUri()->getPath() !== '/api/graphql') {
            return null;
        }
        $header = $request->getHeaderLine('Authorization');
        if (!preg_match('/\ABearer (\S+)\z/iD', $header, $matches)) {
            return null;
        }
        $secret = $matches[1];
        if (str_starts_with($secret, GraphqlTokensTable::PREFIX)) {
            $id = TableRegistry::getTableLocator()->get('GraphqlTokens')->findActiveOwner($secret);

            return $id === null ? null : ['id' => $id];
        }

        // Preserve the temporary environment-configured bootstrap credential.
        $hash = (string)Configure::read('Graphql.tokenHash', getenv('CAPS_GRAPHQL_TOKEN_SHA256') ?: '');
        $username = (string)Configure::read('Graphql.username', getenv('CAPS_GRAPHQL_TOKEN_USER') ?: '');
        if ($username === '' || !preg_match('/\A[a-f0-9]{64}\z/D', $hash)
            || !preg_match('/\A[a-f0-9]{64}\z/iD', $secret)
            || !hash_equals($hash, hash('sha256', $secret))) {
            return null;
        }

        return ['username' => $username];
    }

    public static function matchesToken(ServerRequestInterface $request): bool
    {
        return self::tokenOwner($request) !== null;
    }

    /** Resolve a persisted identity, never an explicit bearer credential. */
    public static function sessionUser(ServerRequestInterface $request): ?User
    {
        if ($request->hasHeader('Authorization')) {
            return null;
        }
        $identity = $request->getAttribute('identity');
        if (!$identity instanceof IdentityInterface) {
            return null;
        }
        $username = $identity->getIdentifier();
        $id = $identity->getOriginalData()['id'] ?? null;
        if (!is_string($username) || $username === ''
            || (!is_int($id) && !(is_string($id) && ctype_digit($id)))) {
            return null;
        }

        return TableRegistry::getTableLocator()->get('Users')->find()
            ->where(['id' => $id, 'username' => $username])->first();
    }

    /** Recheck the stored role on every call; never fall back from an invalid bearer. */
    public static function status(ServerRequestInterface $request): int
    {
        if ($request->hasHeader('Authorization')) {
            $owner = self::tokenOwner($request);
            if ($owner === null) {
                return 401;
            }
            $user = TableRegistry::getTableLocator()->get('Users')->find()->where($owner)->first();
        } else {
            if (!$request->getAttribute('identity') instanceof IdentityInterface) {
                return 401;
            }
            $user = self::sessionUser($request);
        }

        return $user !== null && $user->isAdmin() ? 200 : 403;
    }
}
