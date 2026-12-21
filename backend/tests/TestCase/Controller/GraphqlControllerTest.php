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

    protected array $fixtures = ['app.Users'];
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
