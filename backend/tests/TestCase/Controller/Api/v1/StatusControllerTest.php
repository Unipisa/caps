<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class StatusControllerTest extends EndpointTestCase
{
    public static function actors(): array
    {
        return [['owner', 1], ['other', 3], ['supervisor', 4], ['admin', 2], ['bearer', 2]];
    }

    #[DataProvider('actors')]
    public function testStatusReturnsAuthenticatedIdentityAndOnlyClientSettings(string $actor, int $id): void
    {
        $this->asActor($actor);
        $this->api('get', 'status');
        $data = $this->apiResponse()['data'];
        $this->assertSame($id, $data['user']['id']);
        $this->assertEqualsCanonicalizing(
            ['user-instructions', 'cds', 'disclaimer', 'department', 'approval-signature-text'],
            array_keys($data['settings'])
        );
        $this->assertTrue($data['form_templates_enabled']);
        $this->assertTrue($data['degree_sessions_enabled']);
        $this->assertArrayHasKey('timezone', $data);
    }

    public function testAnonymousStatusRequiresLogin(): void
    {
        $this->api('get', 'status');
        $this->assertRedirectContains('/users/login');
        $this->assertResponseNotContains('sentinel-password-hash');
    }
}
