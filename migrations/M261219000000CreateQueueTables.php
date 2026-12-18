<?php

declare(strict_types=1);

namespace Irice\QueueLite\Migration;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\MigrationInterface;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;

/**
 * Creates queue_jobs and queue_failed_jobs on PostgreSQL, MySQL/MariaDB or SQLite.
 *
 * Requires yiisoft/db-migration. Register this namespace/path in your migration config, e.g.
 *   'sourceNamespaces' => ['Yiisoft\\Db\\Migration', 'App\\Migration', 'Irice\\QueueLite\\Migration'],
 *   'sourcePaths' => [..., dirname(__DIR__) . '/vendor/irice/queue-lite/migrations'],
 * or copy this file into your own migrations directory.
 */
final class M261219000000CreateQueueTables implements MigrationInterface, RevertibleMigrationInterface
{
    public function up(MigrationBuilder $b): void
    {
        $driver = $b->getDb()->getDriverName();
        if ($driver === 'mysql') {
            $this->upMysql($b);

            return;
        }

        $pgsql = $driver === 'pgsql';
        $id = $pgsql ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $json = $pgsql ? 'JSONB' : 'TEXT';

        self::exec($b, <<<SQL
CREATE TABLE IF NOT EXISTS queue_jobs (
    id {$id},
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload {$json} NOT NULL DEFAULT '{}',
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    available_at BIGINT NOT NULL,
    reserved_at BIGINT NULL,
    created_at BIGINT NOT NULL
)
SQL);
        self::exec($b, 'CREATE INDEX IF NOT EXISTS idx_queue_jobs_reserve ON queue_jobs (queue, available_at, reserved_at)');

        self::exec($b, <<<SQL
CREATE TABLE IF NOT EXISTS queue_failed_jobs (
    id {$id},
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload {$json} NOT NULL DEFAULT '{}',
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    exception TEXT NULL,
    failed_at BIGINT NOT NULL
)
SQL);
        self::exec($b, 'CREATE INDEX IF NOT EXISTS idx_queue_failed_jobs_queue ON queue_failed_jobs (queue, failed_at)');
    }

    /**
     * MySQL / MariaDB (InnoDB, utf8mb4). Indexes are declared inline because MySQL has no
     * CREATE INDEX IF NOT EXISTS.
     */
    private function upMysql(MigrationBuilder $b): void
    {
        self::exec($b, <<<SQL
CREATE TABLE IF NOT EXISTS queue_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload LONGTEXT NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    max_attempts INT NOT NULL DEFAULT 3,
    available_at BIGINT NOT NULL,
    reserved_at BIGINT NULL,
    created_at BIGINT NOT NULL,
    INDEX idx_queue_jobs_reserve (queue, available_at, reserved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        self::exec($b, <<<SQL
CREATE TABLE IF NOT EXISTS queue_failed_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload LONGTEXT NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    max_attempts INT NOT NULL DEFAULT 3,
    exception LONGTEXT NULL,
    failed_at BIGINT NOT NULL,
    INDEX idx_queue_failed_jobs_queue (queue, failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(MigrationBuilder $b): void
    {
        self::exec($b, 'DROP TABLE IF EXISTS queue_failed_jobs');
        self::exec($b, 'DROP TABLE IF EXISTS queue_jobs');
    }

    private static function exec(MigrationBuilder $b, string $sql): void
    {
        $db = $b->getDb();
        if (method_exists($db, 'getPdo')) {
            $pdo = $db->getPdo();
            if ($pdo instanceof PDO) {
                $pdo->exec($sql);

                return;
            }
        }

        $b->execute($sql);
    }
}
