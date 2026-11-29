<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use PHPUnit\Framework\Attributes\DataProvider;

class SettingsControllerTest extends EndpointTestCase
{
    public static function actors(): array
    {
        return [['owner', false], ['other', false], ['supervisor', false], ['admin', true]];
    }

    #[DataProvider('actors')]
    public function testSettingsReadAndUpdateAreAdminOnly(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->get('/settings');
        $this->assertResponseCode($allowed ? 200 : 403);
        $before = $this->snapshot(['Settings', 'Users', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/settings', ['Lorem ipsum dolor sit amet' => 'Updated setting']);
        if ($allowed) {
            $this->assertRedirect('/settings');
            $this->assertSame('Updated setting', $this->getTableLocator()->get('Settings')->find()
                ->where(['field' => 'Lorem ipsum dolor sit amet'])->firstOrFail()->value);
        } else {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['Settings', 'Users', 'Logs']));
        }
        $this->assertMailCount(0);
    }
}
