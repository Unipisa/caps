<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Driver\Postgres;
use Cake\Datasource\ConnectionManager;
use RuntimeException;

/**
 * Lazily opens an explicitly configured analytical connection. It may use
 * the main CAPS database credentials or a dedicated least-privilege account.
 * Do not silently fall back to the default connection.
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
