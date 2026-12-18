<?php

declare(strict_types=1);

namespace Irice\QueueLite\Driver;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\ExpressionInterface;
use Yiisoft\Db\Exception\Exception as DbException;
use Yiisoft\Db\Exception\InvalidConfigException;
use Irice\QueueLite\Contract\ClockInterface;
use Irice\QueueLite\Contract\DriverInterface;
use Irice\QueueLite\Contract\FailedJobStorageInterface;
use Irice\QueueLite\Contract\PayloadSerializerInterface;
use Irice\QueueLite\Contract\TouchableDriverInterface;
use Irice\QueueLite\Message\JobEnvelope;
use Irice\QueueLite\Message\JsonPayloadSerializer;
use Irice\QueueLite\Message\PushOptions;
use Irice\QueueLite\Support\SystemClock;

/**
 * Database-backed driver on top of yiisoft/db.
 *
 * PostgreSQL uses an atomic "UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED) RETURNING *"
 * so many workers can reserve concurrently. MySQL >= 8.0.1 and MariaDB >= 10.6 lock the next job
 * with "SELECT ... FOR UPDATE SKIP LOCKED" inside a transaction and then mark it reserved. Other
 * DBMS (SQLite, older MySQL/MariaDB) use a transaction with a conditional UPDATE, which is always
 * correct but lets concurrent workers collide on the same row.
 *
 * A reserved job whose reserved_at is older than the visibility timeout is considered stale
 * (e.g. the worker crashed) and becomes reservable again. Long-running handlers can call
 * {@see touch()} to push reserved_at forward (heartbeat).
 *
 * A reservation is identified by (id, attempts): attempts is incremented on every reservation,
 * so a worker whose reservation expired and was taken over by another worker can no longer
 * ack, release, fail or touch the job.
 *
 * All timestamps are stored as Unix epoch seconds (BIGINT).
 */
final class DbDriver implements DriverInterface, FailedJobStorageInterface, TouchableDriverInterface
{
    private readonly string $jobsTable;
    private readonly string $failedTable;
    private readonly PayloadSerializerInterface $serializer;
    private readonly ClockInterface $clock;
    private readonly LoggerInterface $logger;
    private ?bool $mysqlSkipLocked = null;

    public function __construct(
        private readonly ConnectionInterface $db,
        string $jobsTable = 'queue_jobs',
        string $failedTable = 'queue_failed_jobs',
        private readonly int $visibilityTimeout = 300,
        private readonly int $defaultMaxAttempts = 3,
        private readonly string $defaultQueue = 'default',
        ?PayloadSerializerInterface $serializer = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be >= 1 second.');
        }
        $this->jobsTable = self::assertIdentifier($jobsTable);
        $this->failedTable = self::assertIdentifier($failedTable);
        $this->serializer = $serializer ?? new JsonPayloadSerializer();
        $this->clock = $clock ?? new SystemClock();
        $this->logger = $logger ?? new NullLogger();
    }

    public function push(string $jobName, array $payload, ?PushOptions $options = null): string
    {
        $options = PushOptions::from($options);
        $now = $this->clock->now();

        return $this->insertJob([
            'queue' => $options->queue ?? $this->defaultQueue,
            'job_name' => $jobName,
            'payload' => $this->encodePayload($payload),
            'attempts' => 0,
            'max_attempts' => max(1, $options->maxAttempts ?? $this->defaultMaxAttempts),
            'available_at' => $now + max(0, $options->delaySeconds),
            'reserved_at' => null,
            'created_at' => $now,
        ]);
    }

    public function reserve(string $queue = 'default', int $waitSeconds = 0): ?JobEnvelope
    {
        $deadline = microtime(true) + max(0, $waitSeconds);

        do {
            $envelope = match (true) {
                $this->isPgsql() => $this->reservePgsql($queue),
                $this->supportsMysqlSkipLocked() => $this->reserveMysql($queue),
                default => $this->reserveFallback($queue),
            };

            if ($envelope !== null) {
                return $envelope;
            }

            if (microtime(true) >= $deadline) {
                return null;
            }

            $this->clock->sleep(min(0.5, max(0.0, $deadline - microtime(true))));
        } while (true);
    }

    private function reservePgsql(string $queue): ?JobEnvelope
    {
        $now = $this->clock->now();
        $row = $this->db->createCommand($this->pgsqlReserveSql(), [
            ':now' => $now,
            ':stale' => $now - $this->visibilityTimeout,
            ':queue' => $queue,
        ])->queryOne();

        return $row === null ? null : $this->hydrate($row, $now);
    }

    /**
     * PostgreSQL atomic reservation using FOR UPDATE SKIP LOCKED.
     */
    public function pgsqlReserveSql(): string
    {
        $t = $this->jobsTable;

        return <<<SQL
UPDATE {$t}
SET reserved_at = :now, attempts = attempts + 1
WHERE id = (
    SELECT id FROM {$t}
    WHERE queue = :queue
      AND available_at <= :now
      AND (reserved_at IS NULL OR reserved_at <= :stale)
    ORDER BY available_at ASC, id ASC
    LIMIT 1
    FOR UPDATE SKIP LOCKED
)
RETURNING *
SQL;
    }

    /**
     * MySQL >= 8.0.1 / MariaDB >= 10.6: lock the next available row with SKIP LOCKED so concurrent
     * workers never wait for or collide on the same job, then mark it reserved in the same transaction.
     */
    private function reserveMysql(string $queue): ?JobEnvelope
    {
        return $this->db->transaction(function () use ($queue): ?JobEnvelope {
            $now = $this->clock->now();
            $t = $this->jobsTable;
            $id = $this->db->createCommand($this->mysqlReserveSelectSql(), [
                ':queue' => $queue,
                ':now' => $now,
                ':stale' => $now - $this->visibilityTimeout,
            ])->queryScalar();

            if ($id === false || $id === null) {
                return null;
            }

            $this->db->createCommand(
                "UPDATE {$t} SET reserved_at = :now, attempts = attempts + 1 WHERE id = :id",
                [':now' => $now, ':id' => $id],
            )->execute();

            $row = $this->db->createCommand("SELECT * FROM {$t} WHERE id = :id", [':id' => $id])->queryOne();

            return $row === null ? null : $this->hydrate($row, $now);
        });
    }

    /**
     * MySQL / MariaDB locking read used by {@see reserveMysql()}.
     */
    public function mysqlReserveSelectSql(): string
    {
        $t = $this->jobsTable;

        return <<<SQL
SELECT id FROM {$t}
WHERE queue = :queue
  AND available_at <= :now
  AND (reserved_at IS NULL OR reserved_at <= :stale)
ORDER BY available_at ASC, id ASC
LIMIT 1
FOR UPDATE SKIP LOCKED
SQL;
    }

    /**
     * Whether a MySQL/MariaDB server version string supports "FOR UPDATE SKIP LOCKED"
     * (MySQL 8.0.1+, MariaDB 10.6+).
     */
    public static function mysqlVersionSupportsSkipLocked(string $version): bool
    {
        // Some MariaDB builds report "5.5.5-10.11.6-MariaDB..." for client compatibility.
        $version = (string) preg_replace('/^5\.5\.5-/', '', trim($version));
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $m) !== 1) {
            return false;
        }
        $numeric = sprintf('%d.%d.%d', $m[1], $m[2], $m[3]);

        if (stripos($version, 'mariadb') !== false) {
            return version_compare($numeric, '10.6.0', '>=');
        }

        return version_compare($numeric, '8.0.1', '>=');
    }

    private function supportsMysqlSkipLocked(): bool
    {
        if ($this->mysqlSkipLocked !== null) {
            return $this->mysqlSkipLocked;
        }

        try {
            if ($this->db->getDriverName() !== 'mysql') {
                return $this->mysqlSkipLocked = false;
            }
            $version = $this->db->createCommand('SELECT VERSION()')->queryScalar();
        } catch (DbException|InvalidConfigException) {
            return $this->mysqlSkipLocked = false;
        }

        $this->mysqlSkipLocked = is_string($version) && self::mysqlVersionSupportsSkipLocked($version);
        if (!$this->mysqlSkipLocked) {
            $this->logger->info('queue.db.skip_locked_unavailable', ['server_version' => $version]);
        }

        return $this->mysqlSkipLocked;
    }

    private function reserveFallback(string $queue): ?JobEnvelope
    {
        return $this->db->transaction(function () use ($queue): ?JobEnvelope {
            $now = $this->clock->now();
            $stale = $now - $this->visibilityTimeout;
            $t = $this->jobsTable;

            $id = $this->db->createCommand(
                "SELECT id FROM {$t}
                 WHERE queue = :queue
                   AND available_at <= :now
                   AND (reserved_at IS NULL OR reserved_at <= :stale)
                 ORDER BY available_at ASC, id ASC
                 LIMIT 1",
                [':queue' => $queue, ':now' => $now, ':stale' => $stale],
            )->queryScalar();

            if ($id === false || $id === null) {
                return null;
            }

            $affected = $this->db->createCommand(
                "UPDATE {$t}
                 SET reserved_at = :now, attempts = attempts + 1
                 WHERE id = :id
                   AND (reserved_at IS NULL OR reserved_at <= :stale)",
                [':now' => $now, ':id' => $id, ':stale' => $stale],
            )->execute();

            if ($affected < 1) {
                return null;
            }

            $row = $this->db->createCommand("SELECT * FROM {$t} WHERE id = :id", [':id' => $id])->queryOne();

            return $row === null ? null : $this->hydrate($row, $now);
        });
    }

    public function ack(JobEnvelope $envelope): void
    {
        $affected = $this->db->createCommand()
            ->delete($this->jobsTable, $this->reservationCondition($envelope))
            ->execute();
        if ($affected < 1) {
            $this->reservationLost('ack', $envelope);
        }
    }

    public function release(JobEnvelope $envelope, int $delaySeconds = 0): void
    {
        $affected = $this->db->createCommand()->update(
            $this->jobsTable,
            [
                'reserved_at' => null,
                'available_at' => $this->clock->now() + max(0, $delaySeconds),
            ],
            $this->reservationCondition($envelope),
        )->execute();
        if ($affected < 1) {
            $this->reservationLost('release', $envelope);
        }
    }

    public function fail(JobEnvelope $envelope, Throwable $exception): void
    {
        $this->db->transaction(function () use ($envelope, $exception): void {
            $affected = $this->db->createCommand()
                ->delete($this->jobsTable, $this->reservationCondition($envelope))
                ->execute();
            if ($affected < 1) {
                // Another worker owns the job now; do not record a failure for it.
                $this->reservationLost('fail', $envelope);

                return;
            }

            $this->db->createCommand()->insert($this->failedTable, [
                'queue' => $envelope->queue,
                'job_name' => $envelope->jobName,
                'payload' => $this->serializer->serialize($envelope->payload),
                'attempts' => $envelope->attempts,
                'max_attempts' => $envelope->maxAttempts,
                'exception' => $this->formatException($exception),
                'failed_at' => $this->clock->now(),
            ])->execute();
        });
    }

    public function touch(JobEnvelope $envelope, ?int $seconds = null): bool
    {
        $seconds = max(1, $seconds ?? $this->visibilityTimeout);
        // A job is stale once reserved_at <= now - visibilityTimeout, so this keeps it
        // reserved for exactly $seconds from now.
        $affected = $this->db->createCommand()->update(
            $this->jobsTable,
            ['reserved_at' => $this->clock->now() - $this->visibilityTimeout + $seconds],
            $this->reservationCondition($envelope),
        )->execute();
        if ($affected < 1) {
            $this->reservationLost('touch', $envelope);

            return false;
        }

        return true;
    }

    public function listFailed(?string $queue = null, int $limit = 100): array
    {
        $sql = "SELECT * FROM {$this->failedTable}";
        $params = [];
        if ($queue !== null) {
            $sql .= ' WHERE queue = :queue';
            $params[':queue'] = $queue;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        $rows = $this->db->createCommand($sql, $params)->queryAll();

        return array_map(function (array $row): array {
            $row['id'] = (string) $row['id'];
            $row['attempts'] = (int) $row['attempts'];
            if (array_key_exists('max_attempts', $row)) {
                $row['max_attempts'] = (int) $row['max_attempts'];
            }
            $row['failed_at'] = (int) $row['failed_at'];
            $row['payload'] = $this->decodePayload($row['payload']);

            return $row;
        }, $rows);
    }

    public function retryFailed(string $id): ?string
    {
        if (!self::isRowId($id)) {
            return null;
        }

        return $this->db->transaction(function () use ($id): ?string {
            $row = $this->db->createCommand(
                "SELECT * FROM {$this->failedTable} WHERE id = :id",
                [':id' => $id],
            )->queryOne();

            if ($row === null) {
                return null;
            }

            $newId = $this->requeueFailedRow($row);
            $this->db->createCommand()->delete($this->failedTable, ['id' => $row['id']])->execute();

            return $newId;
        });
    }

    public function retryAllFailed(?string $queue = null): int
    {
        return $this->db->transaction(function () use ($queue): int {
            $sql = "SELECT * FROM {$this->failedTable}";
            $params = [];
            if ($queue !== null) {
                $sql .= ' WHERE queue = :queue';
                $params[':queue'] = $queue;
            }
            $rows = $this->db->createCommand($sql . ' ORDER BY id ASC', $params)->queryAll();

            foreach ($rows as $row) {
                $this->requeueFailedRow($row);
                $this->db->createCommand()->delete($this->failedTable, ['id' => $row['id']])->execute();
            }

            return count($rows);
        });
    }

    public function deleteFailed(string $id): bool
    {
        if (!self::isRowId($id)) {
            return false;
        }

        return $this->db->createCommand()->delete($this->failedTable, ['id' => $id])->execute() > 0;
    }

    public function clearFailed(?string $queue = null): int
    {
        return $this->db->createCommand()->delete($this->failedTable, $queue === null ? '' : ['queue' => $queue])->execute();
    }

    /**
     * Number of jobs in the jobs table (optionally for one queue), reserved or not.
     */
    public function countPending(?string $queue = null): int
    {
        $sql = "SELECT COUNT(*) FROM {$this->jobsTable}";
        $params = [];
        if ($queue !== null) {
            $sql .= ' WHERE queue = :queue';
            $params[':queue'] = $queue;
        }

        return (int) $this->db->createCommand($sql, $params)->queryScalar();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function requeueFailedRow(array $row): string
    {
        $now = $this->clock->now();
        $payload = $this->encodePayload($this->decodePayload($row['payload']));

        return $this->insertJob([
            'queue' => $row['queue'],
            'job_name' => $row['job_name'],
            'payload' => $payload,
            'attempts' => 0,
            'max_attempts' => max(1, isset($row['max_attempts']) ? (int) $row['max_attempts'] : $this->defaultMaxAttempts),
            'available_at' => $now,
            'reserved_at' => null,
            'created_at' => $now,
        ]);
    }

    /**
     * Only touch the row if it is still reserved by this reservation. attempts is incremented on
     * every reservation, so (id, attempts, reserved) identifies one reservation even after
     * touch() has moved reserved_at forward.
     *
     * @return array<int|string, mixed>
     */
    private function reservationCondition(JobEnvelope $envelope): array
    {
        return [
            'and',
            ['id' => $envelope->driverMeta['row_id'] ?? $envelope->id, 'attempts' => $envelope->attempts],
            ['not', ['reserved_at' => null]],
        ];
    }

    private function reservationLost(string $operation, JobEnvelope $envelope): void
    {
        $this->logger->warning('queue.db.reservation_lost', [
            'operation' => $operation,
            'job_id' => $envelope->id,
            'queue' => $envelope->queue,
            'job_name' => $envelope->jobName,
            'attempts' => $envelope->attempts,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row, int $reservedAt): JobEnvelope
    {
        return new JobEnvelope(
            id: (string) $row['id'],
            queue: (string) $row['queue'],
            jobName: (string) $row['job_name'],
            payload: $this->decodePayload($row['payload']),
            attempts: (int) $row['attempts'],
            maxAttempts: (int) $row['max_attempts'],
            availableAt: (int) $row['available_at'],
            createdAt: (int) $row['created_at'],
            driverMeta: [
                'row_id' => $row['id'],
                'reserved_at' => isset($row['reserved_at']) ? (int) $row['reserved_at'] : $reservedAt,
            ],
        );
    }

    /**
     * Encode payload for storage. On PostgreSQL a JSON expression is used so the value is bound as
     * JSONB: JsonValue in yiisoft/db 2.x, JsonExpression in 1.x. Other DBMS store the serialized string.
     *
     * @param array<string, mixed> $payload
     */
    private function encodePayload(array $payload): ExpressionInterface|string
    {
        if ($this->isPgsql()) {
            foreach (self::jsonExpressionClasses() as $class) {
                if (class_exists($class)) {
                    $expression = new $class($payload, 'jsonb');
                    if ($expression instanceof ExpressionInterface) {
                        return $expression;
                    }
                }
            }
        }

        return $this->serializer->serialize($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }
        if (is_resource($payload)) {
            $payload = stream_get_contents($payload);
        }

        $decoded = $this->serializer->deserialize((string) ($payload ?? ''));

        // Tolerate rows stored as a JSON string literal (double-encoded JSON).
        if (array_keys($decoded) === ['value'] && is_string($decoded['value'])) {
            $inner = json_decode($decoded['value'], true);
            if (is_array($inner)) {
                return $inner;
            }
        }

        return $decoded;
    }

    private function formatException(Throwable $e): string
    {
        $text = sprintf("%s: %s in %s:%d\n%s", $e::class, $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());

        return mb_strcut($text, 0, 65000);
    }

    /**
     * Insert a row into the jobs table and return its id.
     * Uses the yiisoft/db 2.x API when available, falling back to the 1.x API.
     *
     * @param array<string, mixed> $columns
     */
    private function insertJob(array $columns): string
    {
        $command = $this->db->createCommand();

        $pks = null;
        // yiisoft/db 2.x: insertReturningPks(); 1.x: insertWithReturningPks(). Called dynamically
        // so the same code works (and passes static analysis) against either major version.
        foreach (['insertReturningPks', 'insertWithReturningPks'] as $method) {
            if (method_exists($command, $method)) {
                $result = $command->{$method}($this->jobsTable, $columns);
                $pks = is_array($result) ? $result : [];
                break;
            }
        }
        if ($pks === null) {
            $command->insert($this->jobsTable, $columns)->execute();
            $pks = [];
        }

        $id = $pks['id'] ?? ($pks === [] ? null : reset($pks));
        if ($id === null || $id === false) {
            $id = $this->db->getLastInsertId();
        }

        return (string) $id;
    }

    private function isPgsql(): bool
    {
        try {
            return $this->db->getDriverName() === 'pgsql';
        } catch (DbException|InvalidConfigException) {
            return false;
        }
    }

    /**
     * JSON expression class of yiisoft/db 2.x and 1.x, in order of preference. Kept as plain
     * strings because only one of them exists in any installed yiisoft/db version.
     *
     * @return list<string>
     */
    private static function jsonExpressionClasses(): array
    {
        return [
            'Yiisoft\\Db\\Expression\\Value\\JsonValue',
            'Yiisoft\\Db\\Expression\\JsonExpression',
        ];
    }

    private static function isRowId(string $id): bool
    {
        return preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1;
    }

    private static function assertIdentifier(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid table name "%s".', $name));
        }

        return $name;
    }
}
