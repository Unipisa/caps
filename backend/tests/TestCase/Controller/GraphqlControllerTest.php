<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\Http\Middleware\SessionCsrfProtectionMiddleware;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

final class GraphqlControllerTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = ['app.Users', 'app.GraphqlTokens'];
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Graphql', [
            'enabled' => true,
            'username' => 'alice.verdi',
            'tokenHash' => hash('sha256', self::TOKEN),
        ]);
    }

    protected function tearDown(): void
    {
        Configure::delete('Graphql');
        Configure::delete('AdminToken');
        parent::tearDown();
    }

    private function query(
        ?string $token = self::TOKEN,
        string $query = '{ apiVersion }',
        bool $csrf = false
    ): void {
        $headers = ['Content-Type' => 'application/json'];
        // JSON requests need a CSRF header, not a form-body _csrfToken.
        if ($csrf) {
            $csrfToken = (new SessionCsrfProtectionMiddleware())->createToken();
            $this->session(['csrfToken' => $csrfToken]);
            $headers['X-CSRF-Token'] = $csrfToken;
        }
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $this->configRequest(['headers' => $headers]);
        $this->post('/api/graphql', json_encode(['query' => $query]));
    }

    public function testPersonalTokenWithoutBootstrapConfiguration(): void
    {
        Configure::delete('Graphql.tokenHash');
        Configure::delete('Graphql.username');
        $token = TableRegistry::getTableLocator()->get('GraphqlTokens')->issue(2, 'Analysis', 30);
        $this->query($token);
        $this->assertResponseOk();
        $this->assertResponseContains('"apiVersion":"1"');
    }

    public function testRevokedPersonalTokenDenied(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(2, 'Analysis', 30);
        $tokens->revoke(2, (int)$tokens->find()->firstOrFail()->id);
        $this->query($secret, csrf: true);
        $this->assertResponseCode(401);
    }

    public function testExpiredPersonalTokenDenied(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(2, 'Analysis', 30);
        $tokens->updateAll(['expires_at' => new \Cake\I18n\DateTime('2000-01-01')], ['user_id' => 2]);
        $this->query($secret, csrf: true);
        $this->assertResponseCode(401);
    }

    public function testPersonalTokenRoleChangeDenied(): void
    {
        $secret = TableRegistry::getTableLocator()->get('GraphqlTokens')->issue(2, 'Analysis', 30);
        TableRegistry::getTableLocator()->get('Users')->updateAll(['admin' => false], ['id' => 2]);
        $this->query($secret);
        $this->assertResponseCode(403);
    }

    public function testPersonalTokenCannotAuthenticateRestApi(): void
    {
        $secret = TableRegistry::getTableLocator()->get('GraphqlTokens')->issue(2, 'Analysis', 30);
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $secret]]);
        $this->get('/api/v1/documents');
        $this->assertRedirect();
    }

    public function testConfiguredTokenWithoutCsrf(): void
    {
        $this->query();
        $this->assertResponseOk();
        $this->assertResponseContains('"apiVersion":"1"');
    }

    public function testDisabledEndpoint(): void
    {
        Configure::write('Graphql.enabled', false);
        $this->query(csrf: true);
        $this->assertResponseCode(404);
    }

    public function testTokenForNonAdminDenied(): void
    {
        Configure::write('Graphql.username', 'mario.rossi');
        $this->query();
        $this->assertResponseCode(403);
    }

    public function testAnonymousDenied(): void
    {
        $this->query(null, csrf: true);
        $this->assertResponseCode(401);
    }

    public function testInvalidTokenDoesNotFallBackToSession(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(2)]);
        $this->query(str_repeat('b', 64), csrf: true);
        $this->assertResponseCode(401);
    }

    public function testAdministratorSessionWithCsrf(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(2)]);
        $this->query(null, csrf: true);
        $this->assertResponseOk();
        $this->assertResponseContains('"apiVersion":"1"');
    }

    public function testExplorerFullIntrospectionWithSession(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(2)]);
        // Standard GraphQL.js introspection query used by GraphiQL.
        $query = <<<'GRAPHQL'
query IntrospectionQuery {
  __schema {
    queryType { name kind }
    mutationType { name kind }
    subscriptionType { name kind }
    types { ...FullType }
    directives { name description locations args { ...InputValue } }
  }
}
fragment FullType on __Type {
  kind name description
  fields(includeDeprecated: true) {
    name description args { ...InputValue } type { ...TypeRef }
    isDeprecated deprecationReason
  }
  inputFields { ...InputValue }
  interfaces { ...TypeRef }
  enumValues(includeDeprecated: true) { name description isDeprecated deprecationReason }
  possibleTypes { ...TypeRef }
}
fragment InputValue on __InputValue {
  name description type { ...TypeRef } defaultValue
}
fragment TypeRef on __Type {
  kind name
  ofType { name kind ofType { name kind ofType { name kind ofType { name kind
    ofType { name kind ofType { name kind ofType { name kind ofType { name kind
      ofType { name kind }
    } } } }
  } } } }
}
GRAPHQL;
        $this->query(null, $query, csrf: true);
        $this->assertResponseOk();
        $this->assertResponseNotContains('"errors"');
        $this->assertResponseContains('"coursePopularity"');
        $this->assertResponseContains('"mutationType":null');
    }

    public function testAdministratorSessionWithoutCsrfDenied(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(2)]);
        $this->query(null);
        $this->assertResponseCode(403);
    }

    public function testNonAdministratorSessionWithCsrfDenied(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(1)]);
        $this->query(null, csrf: true);
        $this->assertResponseCode(403);
    }

    public function testSessionAdministratorRoleRevocationTakesEffect(): void
    {
        $users = TableRegistry::getTableLocator()->get('Users');
        $this->session(['Auth' => $users->get(2)]);
        $users->updateAll(['admin' => false], ['id' => 2]);
        $this->query(null, csrf: true);
        $this->assertResponseCode(403);
    }

    public function testInvalidTokenWithoutCsrfDenied(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(2)]);
        $this->query(str_repeat('b', 64));
        $this->assertResponseCode(403);
    }

    public function testExistingAdministratorTokenNotAccepted(): void
    {
        Configure::write('AdminToken', ['token' => 'legacy-token', 'username' => 'alice.verdi']);
        $this->query('legacy-token');
        $this->assertResponseCode(401);
    }

    public function testGraphqlTokenDoesNotAuthenticateRestApi(): void
    {
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . self::TOKEN]]);
        $this->get('/api/v1/documents');
        $this->assertRedirect();
    }

    public function testMutationRejected(): void
    {
        $this->query(self::TOKEN, 'mutation { apiVersion }');
        $this->assertResponseOk();
        $this->assertResponseContains('"errors"');
        $this->assertResponseNotContains('"apiVersion":"1"');
    }

    public function testBodyAtExactLimitAccepted(): void
    {
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . self::TOKEN,
        ]]);
        $body = str_pad('{"query":"{ apiVersion }"}', 16384, ' ');
        $this->post('/api/graphql', $body);
        $this->assertResponseOk();
        $this->assertResponseContains('"apiVersion":"1"');
    }

    public function testBodyAboveLimitRejected(): void
    {
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . self::TOKEN,
        ]]);
        $body = str_pad('{"query":"{ apiVersion }"}', 16385, ' ');
        $this->post('/api/graphql', $body);
        $this->assertResponseCode(413);
    }

    public function testGetNotAllowed(): void
    {
        $this->get('/api/graphql');
        $this->assertResponseCode(405);
    }
}
