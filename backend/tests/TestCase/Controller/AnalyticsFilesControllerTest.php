<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

final class AnalyticsFilesControllerTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = ['app.Users', 'app.GraphqlTokens', 'app.Documents'];
    private array $previous = [];

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Graphql.enabled', true);
        foreach (['CAPS_ANALYTICS_RECORDS_ENABLED','CAPS_ANALYTICS_FILES_ENABLED'] as $name) {
            $this->previous[$name] = getenv($name);
            putenv($name . '=true');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        Configure::delete('Graphql');
        parent::tearDown();
    }

    private function download(?string $token): void
    {
        $this->configRequest(['headers' => $token === null ? [] : ['Authorization' => 'Bearer ' . $token]]);
        $this->get('/api/files/documents/1');
    }

    public function testFileTokenOnly(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $this->download($tokens->issue(2, 'Files', 30, 'files'));
        $this->assertResponseOk();
        $this->assertResponseEquals('Lorem ipsum dolor sit amet');
        $this->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertHeaderContains('Content-Disposition', 'attachment;');
    }

    public function testGraphqlTokenDenied(): void
    {
        $this->download(TableRegistry::getTableLocator()->get('GraphqlTokens')->issue(2, 'GraphQL', 30));
        $this->assertResponseCode(401);
    }

    public function testNonAdminDenied(): void
    {
        $this->download(TableRegistry::getTableLocator()->get('GraphqlTokens')->issue(1, 'Files', 30, 'files'));
        $this->assertResponseCode(403);
    }

    public function testRevokedFileTokenDenied(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(2, 'Files', 30, 'files');
        $tokens->revoke(2, (int)$tokens->find()->firstOrFail()->id);
        $this->download($secret);
        $this->assertResponseCode(401);
    }

    public function testFileTokenCannotAuthenticateGraphql(): void
    {
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $secret = $tokens->issue(2, 'Files', 30, 'files');
        self::assertNull($tokens->findActiveOwner($secret));
        self::assertSame(2, $tokens->findActiveOwner($secret, 'files'));
    }

    public function testDisabledEndpoint(): void
    {
        putenv('CAPS_ANALYTICS_FILES_ENABLED=false');
        $this->download(null);
        $this->assertResponseCode(404);
    }
}
