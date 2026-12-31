<?php

namespace App\ClientDatabase;

use App\Security\SecretBox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Opens a connection to a client database (MySQL) with a short timeout. Only SELECTs are ever run on it.
 *
 * With TENANCY_REGISTRY=pgsql the connection registered for the central tenancy registry (db_name = control2_mt,
 * or TENANCY_MYSQL_NAME) is opened on its Supabase Postgres instead, using the same TENANCY_PG_* variables as the
 * API (api-platform-multi-tenancy#61). Databases of other companies are never redirected.
 */
class ClientConnectionFactory
{
    private const REGISTRY_DB = 'control2_mt';

    public function __construct(private readonly SecretBox $box)
    {
    }

    /** @param array{host: string, port: int, db_name: string, username: string, password: string} $db */
    public function connect(array $db): Connection
    {
        return DriverManager::getConnection($this->params($db));
    }

    /**
     * @param array{host: string, port: int, db_name: string, username: string, password: string} $db
     * @return array<string, mixed>
     */
    public function params(array $db): array
    {
        if ('pgsql' === strtolower(self::env('TENANCY_REGISTRY')) && $db['db_name'] === self::env('TENANCY_MYSQL_NAME', self::REGISTRY_DB)) {
            $port = (int) self::env('TENANCY_PG_PORT', '5432');

            return [
                'driver' => 'pdo_pgsql',
                'host' => self::env('TENANCY_PG_HOST'),
                'port' => $port,
                'dbname' => self::env('TENANCY_PG_NAME', 'postgres'),
                'user' => self::env('TENANCY_PG_USER'),
                'password' => self::env('TENANCY_PG_PASSWORD'),
                'sslmode' => self::env('TENANCY_PG_SSLMODE', 'require'),
                // The transaction pooler (6543) has no server-side prepared statements.
                'driverOptions' => [\PDO::ATTR_TIMEOUT => 5, \PDO::ATTR_EMULATE_PREPARES => 6543 === $port],
            ];
        }

        return [
            'driver' => 'pdo_mysql',
            'host' => $db['host'],
            'port' => $db['port'],
            'dbname' => $db['db_name'],
            'user' => $db['username'],
            'password' => $this->box->reveal($db['password']),
            'charset' => 'utf8mb4',
            'driverOptions' => [\PDO::ATTR_TIMEOUT => 5],
        ];
    }

    private static function env(string $name, string $default = ''): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return false === $value || '' === (string) $value ? $default : (string) $value;
    }
}
