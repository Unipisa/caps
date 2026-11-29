<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Entity;

use App\Model\Entity\User;
use Cake\TestSuite\TestCase;

class UserTest extends TestCase
{
    public function testPasswordIsHiddenWithoutBreakingPasswordChecks(): void
    {
        $user = new User(['username' => 'test.user']);
        $user->password = 'test-password';

        $this->assertTrue($user->checkPassword('test-password'));
        $this->assertFalse($user->checkPassword('wrong-password'));
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('password', json_decode(json_encode($user), true));
        $this->assertNotSame('test-password', $user->password);
    }
}
