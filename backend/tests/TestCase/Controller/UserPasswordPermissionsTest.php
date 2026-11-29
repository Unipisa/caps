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
    public function testLocalLoginUsesPasswordAndDoesNotAcceptSubmittedRoles(): void
    {
        $users = $this->getTableLocator()->get('Users');
        $user = $users->get(1);
        $user->password = 'Login password for tests!';
        $users->saveOrFail($user);
        $this->enableCsrfToken();
        $this->post('/users/login', ['username' => 'mario.rossi', 'password' => 'Login password for tests!', 'admin' => true]);
        $this->assertRedirect('/');
        $this->assertSession(1, 'Auth.id');
        $this->assertFalse($users->get(1)->admin);
    }

    public function testInvalidPasswordCannotCreateAnAuthenticatedSession(): void
    {
        $users = $this->getTableLocator()->get('Users');
        $user = $users->get(1);
        $user->password = 'Actual login password';
        $users->saveOrFail($user);
        $before = $this->snapshot(['Users', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/users/login', ['username' => 'mario.rossi', 'password' => 'wrong']);
        $this->assertResponseOk();
        $this->assertSession(null, 'Auth');
        $this->assertEquals($before, $this->snapshot(['Users', 'Logs']));
    }

    public function testLogoutRemovesTheAuthenticatedIdentity(): void
    {
        $this->asActor('owner');
        $this->get('/users/logout');
        $this->assertRedirect();
        $this->assertSession(null, 'Auth');
    }

    public static function invalidOAuthStates(): array
    {
        return [[null, 'unsolicited'], ['expected', null], ['expected', 'wrong']];
    }

    #[DataProvider('invalidOAuthStates')]
    public function testOAuthCallbackRejectsMissingOrWrongStateBeforeRemoteCalls(?string $expected, ?string $provided): void
    {
        if ($expected !== null) {
            $this->session(['oauth-state' => $expected]);
        }
        $before = $this->snapshot(['Users', 'Logs']);
        $this->get('/users/oauth2-callback?' . http_build_query(['state' => $provided, 'code' => 'untrusted-code']));
        $this->assertRedirect('/users/login');
        $this->assertSession(null, 'Auth');
        $this->assertEquals($before, $this->snapshot(['Users', 'Logs']));
    }

}
