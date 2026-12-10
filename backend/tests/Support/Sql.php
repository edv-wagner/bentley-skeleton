<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Small helpers for the tests that look at the database from outside the code under test.
 */
final class Sql
{
    /**
     * A single integer, typically a COUNT.
     *
     * @param array<string, string> $params
     */
    public static function int(Connection $connection, string $sql, array $params = []): int
    {
        $value = $connection->fetchOne($sql, $params);
        \assert(\is_int($value) || \is_string($value));

        return (int) $value;
    }

    /**
     * A connection of its own to the same database, so that what it sees and what it can lock is
     * what another request would see and lock, not what the connection under test shares with
     * itself.
     */
    public static function anotherConnection(Connection $like): Connection
    {
        $params = $like->getParams();

        $text = static fn (string $key): string => isset($params[$key]) && \is_string($params[$key]) ? $params[$key] : '';
        $port = isset($params['port']) && \is_int($params['port']) ? $params['port'] : 5432;

        return DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $text('host'),
            'port' => $port,
            'user' => $text('user'),
            'password' => $text('password'),
            'dbname' => $text('dbname'),
        ]);
    }
}
