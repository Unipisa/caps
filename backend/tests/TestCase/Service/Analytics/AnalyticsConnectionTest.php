<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\Service\Analytics\AnalyticsConnection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Driver\Postgres;
use Cake\Datasource\ConnectionManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AnalyticsConnectionTest extends TestCase
{
    private const SETTINGS = [
        'ENABLED' => 'true',
        'DRIVER' => 'mysql',
        'HOST' => 'caps-db',
        'DATABASE' => 'caps',
        'USERNAME' => 'caps_analytics',
        'PASSWORD' => 'synthetic-test-secret',
    ];

    public function testSeparateConfiguration(): void
    {
        $config = AnalyticsConnection::configuration(self::SETTINGS);
        self::assertSame(Mysql::class, $config['driver']);
        self::assertSame('caps_analytics', $config['username']);
        self::assertFalse($config['persistent']);
        self::assertFalse($config['log']);
        $config = AnalyticsConnection::configuration(['DRIVER' => 'postgres'] + self::SETTINGS);
        self::assertSame(Postgres::class, $config['driver']);
    }

    public function testMainDatabaseUsernameIsAccepted(): void
    {
        $default = ConnectionManager::getConfig('default');
        $username = $default['username'];
        self::assertIsString($username);
        self::assertNotSame('', $username);

        $settings = ['USERNAME' => $username] + self::SETTINGS;
        $previous = [];
        foreach ($settings as $key => $value) {
            $name = 'CAPS_ANALYTICS_' . $key;
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        try {
            // The connection is lazy: no external database is contacted here.
            $connection = AnalyticsConnection::connect();
            self::assertSame($username, ConnectionManager::getConfig('analytics')['username']);
            self::assertSame(ConnectionManager::get('analytics'), $connection);
        } finally {
            ConnectionManager::drop('analytics');
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public function testDisabledByDefault(): void
    {
        $this->expectException(RuntimeException::class);
        AnalyticsConnection::configuration([]);
    }

    public function testIncompleteCredentialsFailClosed(): void
    {
        $this->expectException(RuntimeException::class);
        AnalyticsConnection::configuration(['PASSWORD' => ''] + self::SETTINGS);
    }

    public function testUnsupportedDriverRejected(): void
    {
        $this->expectException(RuntimeException::class);
        AnalyticsConnection::configuration(['DRIVER' => 'sqlite'] + self::SETTINGS);
    }
}
