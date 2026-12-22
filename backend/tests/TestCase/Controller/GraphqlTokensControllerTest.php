<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;

final class GraphqlTokensControllerTest extends MyIntegrationTestCase
{
    public array $fixtures = [
        'app.Users', 'app.GraphqlTokens', 'app.Settings', 'app.FormTemplates', 'app.DegreeSessions',
    ];
    private const PAGE = '/analytics/api-access';

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Graphql.enabled', true);
    }

    protected function tearDown(): void
    {
        Configure::delete('Graphql');
        Configure::delete('AdminToken');
        parent::tearDown();
    }

    public function testAdminCanOpenExplorerWithoutToken(): void
    {
        $this->adminSession();
        $this->get('/analytics/explorer');
        $this->assertResponseOk();
        $this->assertResponseContains('caps-graphql-explorer');
        $this->assertResponseContains('data-endpoint="/api/graphql"');
        $this->assertResponseContains('graphql-explorer');
        $this->assertHeader('Cache-Control', 'no-store, private');
    }

    public function testNonAdminCannotOpenExplorer(): void
    {
        $this->studentSession();
        $this->get('/analytics/explorer');
        $this->assertResponseCode(403);
    }

    public function testAnonymousCannotOpenExplorer(): void
    {
        $this->get('/analytics/explorer');
        $this->assertRedirect();
    }

    public function testDisabledExplorer(): void
    {
        $this->adminSession();
        Configure::write('Graphql.enabled', false);
        $this->get('/analytics/explorer');
        $this->assertResponseCode(404);
    }

    public function testAdminCanGenerateTokenAndPlaintextIsNotStored(): void
    {
        $this->adminSession();
        $this->enableCsrfToken();
        $this->post(self::PAGE, ['operation' => 'create', 'label' => 'My analytics', 'days' => '30']);
        $this->assertResponseOk();
        $this->assertResponseContains('Token generato');
        $this->assertResponseContains('My analytics');
        $this->assertHeader('Cache-Control', 'no-store, private');

        $body = (string)$this->_response->getBody();
        $this->assertSame(1, preg_match('/value="(caps_gql_[a-f0-9]{64})"/', $body, $matches));
        $token = TableRegistry::getTableLocator()->get('GraphqlTokens')->find()->firstOrFail();
        $this->assertEquals(2, $token->user_id);
        $this->assertSame(hash('sha256', $matches[1]), $token->token_hash);
        $this->assertResponseNotContains($token->token_hash);

        $this->get(self::PAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('My analytics');
        $this->assertResponseNotContains($matches[1]);
        $this->assertResponseNotContains($token->token_hash);
    }

    public function testNonAdminCannotGenerateToken(): void
    {
        $this->studentSession();
        $this->enableCsrfToken();
        $this->post(self::PAGE, ['operation' => 'create', 'label' => 'Denied', 'days' => '30']);
        $this->assertResponseCode(403);
        $this->assertSame(0, TableRegistry::getTableLocator()->get('GraphqlTokens')->find()->count());
    }

    public function testAnonymousCannotAccessPage(): void
    {
        $this->get(self::PAGE);
        $this->assertRedirect();
    }

    public function testDisabledPage(): void
    {
        $this->adminSession();
        Configure::write('Graphql.enabled', false);
        $this->get(self::PAGE);
        $this->assertResponseCode(404);
    }

    public function testCreateRequiresCsrf(): void
    {
        $this->adminSession();
        $this->post(self::PAGE, ['operation' => 'create', 'label' => 'Denied', 'days' => '30']);
        $this->assertResponseCode(403);
        $this->assertSame(0, TableRegistry::getTableLocator()->get('GraphqlTokens')->find()->count());
    }

    public function testStaleAdministratorSessionCannotIssue(): void
    {
        $this->adminSession();
        TableRegistry::getTableLocator()->get('Users')->updateAll(['admin' => false], ['id' => 2]);
        $this->enableCsrfToken();
        $this->post(self::PAGE, ['operation' => 'create', 'label' => 'Denied', 'days' => '30']);
        $this->assertResponseCode(403);
        $this->assertSame(0, TableRegistry::getTableLocator()->get('GraphqlTokens')->find()->count());
    }

    public function testRevokeRequiresCsrf(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(2, 'My token', 90);
        $id = $tokens->find()->firstOrFail()->id;
        $this->adminSession();
        $this->post(self::PAGE, ['operation' => 'revoke', 'token_id' => $id]);
        $this->assertResponseCode(403);
        $this->assertSame(2, $tokens->findActiveOwner($secret));
    }

    public function testInvalidLifetimeRejected(): void
    {
        $this->adminSession();
        $this->enableCsrfToken();
        $this->post(self::PAGE, ['operation' => 'create', 'label' => 'Denied', 'days' => '999']);
        $this->assertResponseCode(400);
        $this->assertSame(0, TableRegistry::getTableLocator()->get('GraphqlTokens')->find()->count());
    }

    public function testOwnTokenCanBeRevoked(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(2, 'My token', 90);
        $id = $tokens->find()->firstOrFail()->id;
        $this->adminSession();
        $this->enableCsrfToken();
        $this->post(self::PAGE, ['operation' => 'revoke', 'token_id' => $id]);
        $this->assertRedirect();
        $this->assertNotNull($tokens->get($id)->revoked_at);
        $this->assertNull($tokens->findActiveOwner($secret));
    }

    public function testOtherAdministratorsTokensAreNotListedOrRevocable(): void
    {
        $users = TableRegistry::getTableLocator()->get('Users');
        $users->updateAll(['admin' => true], ['id' => 3]);
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(3, 'Other private token', 90);
        $id = $tokens->find()->firstOrFail()->id;
        $this->adminSession();
        $this->get(self::PAGE);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Other private token');
        $this->enableCsrfToken();
        $this->post(self::PAGE, ['operation' => 'revoke', 'token_id' => $id]);
        $this->assertResponseCode(404);
        $this->assertSame(3, $tokens->findActiveOwner($secret));
    }

    public function testLegacyBearerCannotCreatePersonalToken(): void
    {
        Configure::write('AdminToken', ['token' => 'legacy-token', 'username' => 'alice.verdi']);
        $this->configRequest(['headers' => ['Authorization' => 'Bearer legacy-token']]);
        $this->post(self::PAGE, ['operation' => 'create', 'label' => 'Denied', 'days' => '30']);
        $this->assertResponseCode(403);
        $this->assertSame(0, TableRegistry::getTableLocator()->get('GraphqlTokens')->find()->count());
    }
}
