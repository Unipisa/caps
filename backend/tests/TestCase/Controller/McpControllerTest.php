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

    protected array $fixtures = ['app.Users', 'app.McpOauthGrants', 'app.McpClientAssertions'];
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
            'CAPS_MCP_CLIENT_MODE' => 'static',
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
        \Cake\Http\Client::clearMockResponses();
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
        $this->assertSame(self::RESOURCE, json_decode((string)$this->_response->getBody(),true)['resource']);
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
        // form-action also governs the redirect to the client after the decision.
        $this->assertHeaderContains('Content-Security-Policy',
            "form-action 'self' https://" . parse_url(self::CALLBACK, PHP_URL_HOST) . ';');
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


    private function cimdMode(): \App\Mcp\Configuration
    {
        putenv('CAPS_MCP_CLIENT_MODE=cimd');
        // Explicitly remove the former secret and client ID. The configuration
        // is usable without either, and uses only the fixed ChatGPT callback.
        putenv('CAPS_MCP_CLIENT_SECRET_SHA256');
        putenv('CAPS_MCP_CLIENT_ID');
        putenv('CAPS_MCP_REDIRECT_URI');
        return new \App\Mcp\Configuration();
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function mockClientDocuments(\OpenSSLAsymmetricKey $key, array $metadataOverrides = []): void
    {
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $metadata = $metadataOverrides + [
            'client_id'=>\App\Mcp\Configuration::CHATGPT_CLIENT,
            'redirect_uris'=>[self::CALLBACK],
            'token_endpoint_auth_methods_supported'=>['none','private_key_jwt'],
            'token_endpoint_auth_signing_alg'=>'RS256',
            'jwks_uri'=>\App\Mcp\Configuration::CHATGPT_JWKS,
        ];
        \Cake\Http\Client::clearMockResponses();
        foreach ([\App\Mcp\Configuration::CHATGPT_CLIENT=>$metadata,
            \App\Mcp\Configuration::CHATGPT_JWKS=>['keys'=>[[
                'kty'=>'RSA','kid'=>'mock-chatgpt-key','alg'=>'RS256','use'=>'sig',
                'n'=>self::b64($rsa['n']),'e'=>self::b64($rsa['e']),
            ]]]] as $url=>$body) {
            \Cake\Http\Client::addMockResponse('GET',$url,new \Cake\Http\Client\Response(
                ['HTTP/1.1 200 OK','Content-Type: application/json'],json_encode($body,JSON_THROW_ON_ERROR)));
        }
    }

    private function assertion(\OpenSSLAsymmetricKey $key, array $overrides = [], array $headerOverrides = []): string
    {
        $now = time();
        $header = $headerOverrides + ['alg'=>'RS256','kid'=>'mock-chatgpt-key','typ'=>'JWT'];
        $claims = $overrides + [
            'iss'=>\App\Mcp\Configuration::CHATGPT_CLIENT,'sub'=>\App\Mcp\Configuration::CHATGPT_CLIENT,
            'aud'=>'https://caps.example.org/oauth/token','iat'=>$now,'exp'=>$now+120,'jti'=>bin2hex(random_bytes(16)),
        ];
        $message = self::b64(json_encode($header, JSON_THROW_ON_ERROR)).'.'.self::b64(json_encode($claims, JSON_THROW_ON_ERROR));
        openssl_sign($message,$signature,$key,OPENSSL_ALGO_SHA256);
        return $message.'.'.self::b64($signature);
    }

    private function tokenRequest(array $data): void
    {
        // IntegrationTestTrait represents the PHP-parsed form body explicitly:
        // the HTTP harness does not run PHP's SAPI form parser.
        $this->replaceRequest(['environment'=>['CONTENT_TYPE'=>'application/x-www-form-urlencoded'],
            'post'=>$data + ['resource'=>self::RESOURCE,'client_id'=>\App\Mcp\Configuration::CHATGPT_CLIENT]]);
        $this->post('/oauth/token');
    }

    public function testCimdMetadataConsentAndCallback(): void
    {
        $config = $this->cimdMode();
        $this->get('/.well-known/oauth-authorization-server');
        $this->assertResponseOk();
        $metadata = json_decode((string)$this->_response->getBody(),true);
        $this->assertTrue($metadata['client_id_metadata_document_supported']);
        $this->assertSame(['private_key_jwt'],$metadata['token_endpoint_auth_methods_supported']);
        $this->assertArrayNotHasKey('registration_endpoint',$metadata);
        $this->session(['Auth'=>TableRegistry::getTableLocator()->get('Users')->get(1)]);
        $this->get($this->authorizationUrl(['client_id'=>$config->clientId]));
        $this->assertResponseCode(403);
        $this->session(['Auth'=>TableRegistry::getTableLocator()->get('Users')->get(2)]);
        $this->get($this->authorizationUrl(['client_id'=>'https://attacker.example/client.json']));
        $this->assertResponseCode(400);
        $this->get($this->authorizationUrl(['client_id'=>$config->clientId,'redirect_uri'=>'https://attacker.example/callback']));
        $this->assertResponseCode(400);
        $this->get($this->authorizationUrl(['client_id'=>$config->clientId]));
        $this->assertResponseOk();
        $this->assertResponseContains('Authorize ChatGPT');
    }

    public function testCimdSignedExchangeAndReplayProtection(): void
    {
        $config = $this->cimdMode();
        $key = openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $this->mockClientDocuments($key);
        $repo = new \App\Mcp\OAuthRepository($config);
        $server = \App\Mcp\OAuthService::authorization($config,$repo);
        parse_str(parse_url($this->authorizationUrl(['client_id'=>$config->clientId]),PHP_URL_QUERY),$params);
        $auth = $server->validateAuthorizationRequest((new \Cake\Http\ServerRequest())->withQueryParams($params));
        $auth->setUser($repo->user('2'));
        $auth->setAuthorizationApproved(true);
        $response = $server->completeAuthorizationRequest($auth,new \Cake\Http\Response());
        parse_str(parse_url($response->getHeaderLine('Location'),PHP_URL_QUERY),$callback);
        $exchange = ['grant_type'=>'authorization_code','redirect_uri'=>self::CALLBACK,'code'=>$callback['code'],
            'code_verifier'=>str_repeat('a',43),'client_assertion_type'=>'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'];
        $jwt = $this->assertion($key);
        $this->tokenRequest(['client_assertion'=>$jwt,'code_verifier'=>str_repeat('b',43)]+$exchange);
        $this->assertResponseCode(400);
        // Same assertion may not be replayed, even after incorrect PKCE.
        $this->tokenRequest(['client_assertion'=>$jwt]+$exchange);
        $this->assertResponseCode(401);
        $this->tokenRequest(['client_assertion'=>$this->assertion($key)]+$exchange);
        $this->assertResponseOk();
        $tokens=json_decode((string)$this->_response->getBody(),true,32,JSON_THROW_ON_ERROR);
        $resource=\App\Mcp\OAuthService::resource($config,$repo);
        $bearer=fn($token)=>(new \Cake\Http\ServerRequest())->withHeader('Authorization','Bearer '.$token);
        $this->assertSame('2',$resource->validateAuthenticatedRequest($bearer($tokens['access_token']))->getAttribute('oauth_user_id'));
        $this->replaceRequest(['headers'=>['Authorization'=>'Bearer '.$tokens['access_token'],
            'Content-Type'=>'application/json','Accept'=>'application/json, text/event-stream']]);
        $this->post('https://caps.example.org/mcp',json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call',
            'params'=>['name'=>'graphql_query','arguments'=>['query'=>'{ apiVersion }']]],JSON_THROW_ON_ERROR));
        $this->assertResponseOk();
        $this->assertResponseContains('apiVersion');


        $refresh=['grant_type'=>'refresh_token','refresh_token'=>$tokens['refresh_token'],
            'client_assertion_type'=>'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'];
        $jwt=$this->assertion($key,['aud'=>[$config->issuer]]);
        $this->tokenRequest(['client_assertion'=>$jwt]+$refresh);
        $this->assertResponseOk();
        $new=json_decode((string)$this->_response->getBody(),true,32,JSON_THROW_ON_ERROR);
        $this->tokenRequest(['client_assertion'=>$jwt,'refresh_token'=>$new['refresh_token']]+$refresh);
        $this->assertResponseCode(401);
        TableRegistry::getTableLocator()->get('Users')->updateAll(['admin'=>false],['id'=>2]);
        $this->tokenRequest(['client_assertion'=>$this->assertion($key),'refresh_token'=>$new['refresh_token']]+$refresh);
        $this->assertResponseCode(400);
        $this->expectException(\League\OAuth2\Server\Exception\OAuthServerException::class);
        $resource->validateAuthenticatedRequest($bearer($new['access_token']));
    }

    public function testCimdRejectsInvalidClientAssertions(): void
    {
        $this->cimdMode();
        $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $wrong=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $this->mockClientDocuments($key);
        $base=['grant_type'=>'refresh_token','refresh_token'=>'not-a-refresh-token',
            'client_assertion_type'=>'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'];
        foreach ([
            [],
            ['client_secret'=>'test-secret'],
            ['client_assertion'=>$this->assertion($wrong)],
            ['client_assertion'=>$this->assertion($key,['aud'=>'https://another-caps.example/oauth/token'])],
            ['client_assertion'=>$this->assertion($key,['aud'=>['https://caps.example.org/oauth/token','https://other.example']])],
            ['client_assertion'=>$this->assertion($key,['sub'=>'other-client'])],
            ['client_assertion'=>$this->assertion($key,['exp'=>time()-1])],
            ['client_assertion'=>$this->assertion($key,['jti'=>''])],
            ['client_assertion'=>$this->assertion($key,[],['alg'=>'none'])],
            ['client_assertion'=>$this->assertion($key,[],['jku'=>'https://attacker.example/keys'])],
            ['client_assertion'=>$this->assertion($key,[],['kid'=>'unknown-key'])],
            ['client_assertion'=>$this->assertion($key),'client_secret'=>'test-secret'],
        ] as $invalid) {
            $this->tokenRequest($invalid+$base);
            $this->assertResponseCode(401);
        }
        $this->mockClientDocuments($key,['jwks_uri'=>'https://attacker.example/keys']);
        $this->tokenRequest(['client_assertion'=>$this->assertion($key)]+$base);
        $this->assertResponseCode(401);
    }
}
