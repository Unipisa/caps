<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

final class McpControllerTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = ['app.Users', 'app.McpOauthGrants'];
    private array $previous = [];
    private string $private;
    private string $public;
    private const RESOURCE = 'https://caps.example.org/mcp';
    private const CALLBACK = 'https://chatgpt.com/connector_platform_oauth_redirect';

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $this->private = tempnam(TMP, 'mcp-private');
        $this->public = tempnam(TMP, 'mcp-public');
        file_put_contents($this->private, $pem);
        file_put_contents($this->public, openssl_pkey_get_details($key)['key']);
        chmod($this->private, 0600);
        chmod($this->public, 0640);
        foreach ([
            'CAPS_MCP_ENABLED' => 'true',
            'CAPS_MCP_URL' => self::RESOURCE,
            'CAPS_MCP_CLIENT_ID' => 'caps-chatgpt',
            'CAPS_MCP_CLIENT_SECRET_SHA256' => hash('sha256', 'test-secret'),
            'CAPS_MCP_REDIRECT_URI' => self::CALLBACK,
            'CAPS_MCP_PRIVATE_KEY_FILE' => $this->private,
            'CAPS_MCP_PUBLIC_KEY_FILE' => $this->public,
            'CAPS_MCP_ENCRYPTION_KEY' => base64_encode(random_bytes(32)),
        ] as $name => $value) {
            $this->previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        Configure::write('Graphql.enabled', true);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        unlink($this->private);
        unlink($this->public);
        Configure::delete('Graphql');
        parent::tearDown();
    }

    private function authorizationUrl(array $overrides = []): string
    {
        return '/oauth/authorize?' . http_build_query($overrides + [
            'client_id' => 'caps-chatgpt', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
            'resource' => self::RESOURCE, 'scope' => 'mcp:read offline_access', 'state' => 'test-state',
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('a', 43), true)), '+/', '-_'), '='),
        ]);
    }

    public function testMetadataAndUnauthorizedChallenge(): void
    {
        $this->get('/.well-known/oauth-protected-resource/mcp');
        $this->assertResponseOk();
        $metadata = json_decode((string)$this->_response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame(self::RESOURCE, $metadata['resource']);
        $this->assertSame(['https://caps.example.org'], $metadata['authorization_servers']);
        $this->assertContains('mcp:read', $metadata['scopes_supported']);
        $this->configRequest(['headers' => ['Content-Type' => 'application/json']]);
        $this->post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $this->assertResponseCode(401);
        $this->assertHeaderContains('WWW-Authenticate', 'resource_metadata=');
    }

    public function testNonAdminCannotAuthorize(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(1)]);
        $this->get($this->authorizationUrl());
        $this->assertResponseCode(403);
    }

    public function testRejectsUnregisteredCallbackAndPlainPkce(): void
    {
        $this->get($this->authorizationUrl(['redirect_uri' => 'https://example.net/callback']));
        $this->assertResponseCode(400);
        $this->get($this->authorizationUrl(['code_challenge_method' => 'plain']));
        $this->assertResponseCode(400);
    }

    public function testAdminReceivesConsent(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(2)]);
        $this->get($this->authorizationUrl());
        $this->assertResponseOk();
        $this->assertResponseContains('Authorize ChatGPT');
    }
    public function testOAuthExchangeReplayRefreshAndRevocation(): void
    {
        $config = new \App\Mcp\Configuration();
        $repo = new \App\Mcp\OAuthRepository($config);
        $server = \App\Mcp\OAuthService::authorization($config, $repo);
        parse_str(parse_url($this->authorizationUrl(), PHP_URL_QUERY), $params);
        $auth = $server->validateAuthorizationRequest((new \Cake\Http\ServerRequest())->withQueryParams($params));
        $auth->setUser($repo->user('2'));
        $auth->setAuthorizationApproved(true);
        $response = $server->completeAuthorizationRequest($auth, new \Cake\Http\Response());
        parse_str(parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $callback);
        $request = (new \Cake\Http\ServerRequest())->withMethod('POST')->withParsedBody([
            'grant_type' => 'authorization_code', 'client_id' => $config->clientId,
            'client_secret' => 'test-secret', 'redirect_uri' => $config->redirectUri,
            'code' => $callback['code'], 'code_verifier' => str_repeat('a', 43),
        ]);
        $exchange = fn ($req) => $repo->db->transactional(
            fn () => \App\Mcp\OAuthService::authorization($config, $repo)
                ->respondToAccessTokenRequest($req, new \Cake\Http\Response())
        );
        try {
            $exchange($request->withParsedBody(['code_verifier' => str_repeat('b', 43)] + $request->getParsedBody()));
            $this->fail('An invalid verifier was accepted');
        } catch (\League\OAuth2\Server\Exception\OAuthServerException) {
            // A failed exchange must not consume the code.
        }
        $tokens = json_decode((string)$exchange($request)->getBody(), true, 32, JSON_THROW_ON_ERROR);
        $resource = \App\Mcp\OAuthService::resource($config, $repo);
        $bearer = fn ($token) => (new \Cake\Http\ServerRequest())->withHeader('Authorization', 'Bearer ' . $token);
        $validated = $resource->validateAuthenticatedRequest($bearer($tokens['access_token']));
        $this->assertSame(self::RESOURCE, $validated->getAttribute('oauth_client_id'));
        $this->assertSame('2', $validated->getAttribute('oauth_user_id'));
        try {
            $exchange($request);
            $this->fail('Authorization code replay succeeded');
        } catch (\League\OAuth2\Server\Exception\OAuthServerException) {
        }
        $refresh = $request->withParsedBody([
            'grant_type' => 'refresh_token', 'client_id' => $config->clientId,
            'client_secret' => 'test-secret', 'refresh_token' => $tokens['refresh_token'],
        ]);
        $newTokens = json_decode((string)$exchange($refresh)->getBody(), true, 32, JSON_THROW_ON_ERROR);
        try {
            $exchange($refresh);
            $this->fail('Refresh token replay succeeded');
        } catch (\League\OAuth2\Server\Exception\OAuthServerException) {
        }
        $repo->revokeUser(2);
        $this->expectException(\League\OAuth2\Server\Exception\OAuthServerException::class);
        $resource->validateAuthenticatedRequest($bearer($newTokens['access_token']));
    }

}
