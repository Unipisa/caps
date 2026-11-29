<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use Authentication\PasswordHasher\DefaultPasswordHasher;
use PHPUnit\Framework\Attributes\DataProvider;

class UserPasswordPermissionsTest extends EndpointTestCase
{
    public static function actors(): array
    {
        return [['owner', true], ['other', false], ['supervisor', false], ['admin', true]];
    }

    #[DataProvider('actors')]
    public function testPasswordChangesEnforceOwnershipWithoutChangingRoles(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $before = $this->snapshot(['Users', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/users/change-password/1', ['new_password' => 'New password for tests!',
            'check_password' => 'New password for tests!', 'admin' => true, 'user_id' => 3]);
        if (!$allowed) {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['Users', 'Logs']));
        } else {
            $this->assertRedirectContains('/users/view');
            $users = $this->getTableLocator()->get('Users');
            $this->assertTrue((new DefaultPasswordHasher())->check('New password for tests!', $users->get(1)->password));
            $this->assertFalse($users->get(1)->admin);
            $this->assertSame('sentinel-password-hash', $users->get(3)->password);
        }
        $this->assertMailCount(0);
    }

    public function testPasswordConfirmationFailureDoesNotSaveAnything(): void
    {
        $this->asActor('owner');
        $before = $this->snapshot(['Users', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/users/change-password/1', ['new_password' => 'different', 'check_password' => 'mismatch']);
        $this->assertResponseOk();
        $this->assertEquals($before, $this->snapshot(['Users', 'Logs']));
    }
}
