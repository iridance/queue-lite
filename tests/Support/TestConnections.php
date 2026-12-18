<?php

declare(strict_types=1);

namespace Irice\QueueLite\Tests\Support;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;

/**
 * Creates yiisoft/db connections for both 1.x (requires SchemaCache) and 2.x.
 */
final class TestConnections
{
    public static function sqliteMemory(): ConnectionInterface
    {
        return new SqliteConnection(new SqliteDriver('sqlite::memory:'), ...self::schemaCacheArg());
    }

    public static function pgsql(string $dsn, string $user, string $password): ConnectionInterface
    {
        return new PgsqlConnection(new PgsqlDriver($dsn, $user, $password), ...self::schemaCacheArg());
    }

    public static function mysql(string $dsn, string $user, string $password): ConnectionInterface
    {
        return new MysqlConnection(new MysqlDriver($dsn, $user, $password), ...self::schemaCacheArg());
    }

    /**
     * @return list<object>
     */
    private static function schemaCacheArg(): array
    {
        if (class_exists(\Yiisoft\Db\Cache\SchemaCache::class) && class_exists(\Yiisoft\Cache\ArrayCache::class)) {
            return [new \Yiisoft\Db\Cache\SchemaCache(new \Yiisoft\Cache\ArrayCache())];
        }

        return [];
    }
}
