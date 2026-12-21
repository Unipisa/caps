<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Driver\Postgres;
use Cake\Datasource\ConnectionManager;
use RuntimeException;

/**
 * Lazily opens a separate analytical connection. Never use the default
 * connection as a fallback. The DBA must enforce read-only SQL privileges.
 */
final class AnalyticsConnection
{
    public static function connect(): Connection
    {
        $settings = [];
        foreach (['ENABLED', 'DRIVER', 'HOST', 'DATABASE', 'USERNAME', 'PASSWORD'] as $key) {
            $settings[$key] = getenv('CAPS_ANALYTICS_' . $key);
        }

        $config = self::configuration($settings);
        $default = ConnectionManager::getConfig('default');
        if (($default['username'] ?? null) === $config['username']) {
            throw new RuntimeException('Analytics requires a separate database identity.');
        }

        if (!ConnectionManager::getConfig('analytics')) {
            ConnectionManager::setConfig('analytics', $config);
        }

        return ConnectionManager::get('analytics');
    }

    /**
     * @param array<string, string|false> $settings Explicit analytics-only settings.
     * @return array<string, mixed>
     */
    public static function configuration(array $settings): array
    {
        if (($settings['ENABLED'] ?? false) !== 'true') {
            throw new RuntimeException('Analytics is disabled.');
        }
        foreach (['DRIVER', 'HOST', 'DATABASE', 'USERNAME', 'PASSWORD'] as $key) {
            if (!is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
                throw new RuntimeException('Incomplete analytics database configuration.');
            }
        }

        $driver = match (strtolower($settings['DRIVER'])) {
            'mysql' => Mysql::class,
            'postgres' => Postgres::class,
            default => throw new RuntimeException('Unsupported analytics database driver.'),
        };

        return [
            'className' => Connection::class,
            'driver' => $driver,
            'host' => $settings['HOST'],
            'database' => $settings['DATABASE'],
            'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'],
            'persistent' => false,
            'timezone' => 'UTC',
            'log' => false,
            'cacheMetadata' => false,
        ];
    }
}
