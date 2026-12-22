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
        $this->assertResponseContains(self::RESOURCE);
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
}
