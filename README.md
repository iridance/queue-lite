# queue-lite

[![CI](https://github.com/iridance/queue-lite/actions/workflows/ci.yml/badge.svg)](https://github.com/iridance/queue-lite/actions/workflows/ci.yml)
[![Latest Stable Version](https://img.shields.io/packagist/v/irice/queue-lite)](https://packagist.org/packages/irice/queue-lite)
[![PHP](https://img.shields.io/packagist/php-v/irice/queue-lite)](https://packagist.org/packages/irice/queue-lite)
[![License](https://img.shields.io/packagist/l/irice/queue-lite)](LICENSE)

English | [繁體中文](README.zh-TW.md)

A lightweight job queue for Yii3 and any PSR-11 application. Database (PostgreSQL, MySQL, MariaDB, SQLite) and AWS SQS drivers, a long-running worker, Symfony Console commands and `yiisoft/config` wiring — without middleware stacks or extra infrastructure.

- Concurrent workers on the database with `FOR UPDATE SKIP LOCKED` (no mutex, no Redis)
- Retries with exponential backoff, a failed-job table and `queue:failed` / `queue:retry`
- Heartbeat (`touch()`) for long-running jobs, and fencing so a stale worker can never ack someone else's job
- At-least-once delivery: make handlers idempotent

## Requirements

| | Version |
| --- | --- |
| PHP | 8.3+ |
| `yiisoft/db` | ^1.0 \|\| ^2.0 (CI runs 2.x) |
| `symfony/console` | ^6.4 \|\| ^7.0 |
| PostgreSQL | 9.5+ (`SKIP LOCKED`); CI runs 16 |
| MySQL / MariaDB | MySQL 8.0+ / MariaDB 10.6+ for `SKIP LOCKED`; older versions work with a slower fallback. CI runs MySQL 8.4, MariaDB 10.11 and 11.4 |
| AWS SQS | `aws/aws-sdk-php` ^3.300 |

## Installation

```bash
composer require irice/queue-lite

# plus the yiisoft/db driver of your database (your app usually has it already)
composer require yiisoft/db-pgsql   # or yiisoft/db-mysql, yiisoft/db-sqlite

# only for the SQS driver
composer require aws/aws-sdk-php
```

## Drivers

| Driver | Use it for |
| --- | --- |
| `db` — `DbDriver` | Production on your existing database. Delayed jobs, stale-reservation recovery, failed-job storage |
| `sqs` — `SqsDriver` | Production on AWS. Long polling, delays up to 15 min, FIFO queues, dead-letter queues |
| `sync` — `SyncDriver` | Local development: runs the handler immediately in the same process |
| `memory` — `InMemoryDriver` | Tests in your application: `pushed()`, `acked()`, `released()`, `failed()`, `pending()` |

## Configuration

### With yiisoft/config

The package registers three config groups through `extra.config-plugin`:

- `params` → `config/params.php` (params key `irice/queue-lite`)
- `common` → `config/common.php` (`DriverInterface`, `QueueInterface`, `HandlerResolverInterface`, `RetryStrategyInterface`, `Worker`)
- `console` → `config/console.php` (the four console commands)

Override what you need in your application's params:

```php
// config/params.php
return [
    'irice/queue-lite' => [
        'driver' => getenv('QUEUE_DRIVER') ?: 'db', // db | sqs | sync | memory
        'defaultQueue' => 'default',
        'defaultMaxAttempts' => 3,
        'db' => [
            'jobsTable' => 'queue_jobs',
            'failedTable' => 'queue_failed_jobs',
            'visibilityTimeout' => 300,
        ],
        'handlers' => [
            'mail.welcome' => App\Queue\SendWelcomeMailHandler::class,
            'order.paid' => App\Queue\OrderPaidHandler::class,
        ],
        'retry' => ['baseDelay' => 5, 'multiplier' => 2.0, 'maxDelay' => 3600, 'jitter' => 0.0],
    ],
];
```

When a `Psr\Log\LoggerInterface` is registered in the container, the worker and drivers log to it.

### Without yiisoft/config

Build the objects yourself, or copy the definitions from `config/common.php` into your DI configuration:

```php
use Irice\QueueLite\Driver\DbDriver;
use Irice\QueueLite\Handler\ContainerHandlerResolver;
use Irice\QueueLite\Queue;
use Irice\QueueLite\Retry\ExponentialBackoffStrategy;
use Irice\QueueLite\Worker\Worker;
use Yiisoft\Db\Connection\ConnectionInterface;

$driver = new DbDriver($container->get(ConnectionInterface::class), visibilityTimeout: 300, logger: $logger);
$queue = new Queue($driver);

$resolver = new ContainerHandlerResolver($container, [
    'mail.welcome' => App\Queue\SendWelcomeMailHandler::class,
]);
$worker = new Worker($driver, $resolver, new ExponentialBackoffStrategy(baseDelay: 5), $logger);
```

Register the commands in your Symfony Console application:

```php
$application->addCommands([
    new \Irice\QueueLite\Console\QueueWorkCommand($worker),
    new \Irice\QueueLite\Console\QueueRunCommand($worker),
    new \Irice\QueueLite\Console\QueueFailedCommand($driver),
    new \Irice\QueueLite\Console\QueueRetryCommand($driver),
]);
```

## Jobs and handlers

A job is a name plus a JSON-serializable payload. You can push raw names, or job objects:

```php
namespace App\Queue;

use Irice\QueueLite\Contract\JobHandlerInterface;
use Irice\QueueLite\Contract\NamedJobInterface;
use Irice\QueueLite\Message\JobEnvelope;

final readonly class SendWelcomeMail implements NamedJobInterface
{
    public function __construct(public int $userId) {}

    public function getJobName(): string { return 'mail.welcome'; }
    public function getQueue(): ?string { return 'mail'; } // null = default queue
    public function toPayload(): array { return ['user_id' => $this->userId]; }

    public static function fromPayload(array $payload): static
    {
        return new self((int) $payload['user_id']);
    }
}

final class SendWelcomeMailHandler implements JobHandlerInterface
{
    public function __construct(private Mailer $mailer) {}

    public function handle(JobEnvelope $envelope): void
    {
        $job = SendWelcomeMail::fromPayload($envelope->payload);
        $this->mailer->sendWelcome($job->userId); // throw to retry
    }
}
```

Without `NamedJobInterface` the job's class name is used as its job name.

Pushing:

```php
use Irice\QueueLite\Contract\QueueInterface;
use Irice\QueueLite\Message\PushOptions;

$queue->pushJob(new SendWelcomeMail($userId));

$queue->push('order.paid', ['order_id' => $orderId], new PushOptions(queue: 'orders', maxAttempts: 5));

$queue->later(300, 'order.paid', ['order_id' => $orderId]); // available in 5 minutes
```

With the `db` driver, a push made inside a transaction on the same connection is committed or rolled back together with your own data.

**Handler resolution:** the `handlers` map (job name → handler class, built by the container) first; otherwise, if the job name is itself a class implementing `JobHandlerInterface`, it is fetched from the container. A job without a handler fails immediately instead of being retried.

**Retries:** a handler that throws is released and retried after `RetryStrategyInterface::delayFor()` seconds (exponential backoff by default) until `maxAttempts` is reached; then the job is failed.

### Long-running jobs (heartbeat)

A reserved job that is not acked within the visibility timeout (DB default 300 s, SQS default 60 s) is assumed lost and given to another worker. Long handlers should call `touch()` regularly:

```php
final class ImportCatalogHandler implements JobHandlerInterface
{
    public function __construct(private QueueInterface $queue, private CatalogImporter $importer) {}

    public function handle(JobEnvelope $envelope): void
    {
        foreach ($this->importer->batches($envelope->payload['file']) as $batch) {
            $this->importer->import($batch);

            // keep the job reserved for another visibility timeout (or: touch($envelope, 600))
            if (!$this->queue->touch($envelope)) {
                return; // reservation lost: another worker may own the job now
            }
        }
    }
}
```

`touch()` is supported by the DB, SQS (`ChangeMessageVisibility`, max 12 h) and in-memory drivers. The sync driver, and custom drivers that do not implement `TouchableDriverInterface`, always return `true`.

## Running workers

```bash
# long-running worker (supervisor, systemd, a container ...)
php yii queue:work --queue=orders --sleep=3
php yii queue:work --queue=orders --max-jobs=1000 --max-time=3600 --memory=256
php yii queue:work --queue=orders --wait=20        # SQS long polling

# process what is available, then exit (cron, scheduled tasks)
php yii queue:run --queue=orders --max-time=50

# failed jobs (DB driver)
php yii queue:failed [--queue=orders] [--limit=100]
php yii queue:retry <failed-id>
php yii queue:retry --all [--queue=orders]
```

Replace `yii` with your console entry point. On SIGTERM / SIGINT (with `ext-pcntl`) the worker finishes the current job, then exits. A database or network error is logged and retried after a pause instead of crashing the worker.

## Database driver

### Tables

Either run the bundled migration (requires `yiisoft/db-migration`):

```php
// migration config
'sourceNamespaces' => ['App\\Migration', 'Irice\\QueueLite\\Migration'],
'sourcePaths' => [__DIR__ . '/../migrations', __DIR__ . '/../vendor/irice/queue-lite/migrations'],
```

It creates PostgreSQL (JSONB), MySQL / MariaDB (InnoDB, utf8mb4) or SQLite tables depending on the connection. You can also copy `migrations/M261219000000CreateQueueTables.php` into your own migrations.

Or run the SQL directly:

```bash
psql "$DATABASE_URL" -f vendor/irice/queue-lite/database/schema.pgsql.sql
mysql your_db < vendor/irice/queue-lite/database/schema.mysql.sql
```

- `queue_jobs`: `id, queue, job_name, payload, attempts, max_attempts, available_at, reserved_at, created_at`, index `(queue, available_at, reserved_at)`
- `queue_failed_jobs`: `id, queue, job_name, payload, attempts, max_attempts, exception, failed_at`

Timestamps are Unix epoch seconds (`BIGINT`).

### How it works

- **Reserving:** PostgreSQL uses a single `UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED) RETURNING *`. MySQL 8.0+ / MariaDB 10.6+ lock the next row with `SELECT ... FOR UPDATE SKIP LOCKED` inside a transaction (detected from the server version). Other databases use a transaction with a conditional `UPDATE`: always correct, but concurrent workers can collide.
- **Recovery:** a job whose `reserved_at` is older than `now - visibilityTimeout` can be reserved again.
- **Fencing:** every reservation increments `attempts`, and the driver identifies a reservation by `(id, attempts)`. After a reservation has expired and the job was taken over, the old worker's ack / release / fail / touch has no effect and logs `queue.db.reservation_lost`.
- **Failed jobs** keep their `max_attempts`; `queue:retry` re-queues them with the same limit.

## SQS driver

```php
// params
'irice/queue-lite' => [
    'driver' => 'sqs',
    'sqs' => [
        'region' => 'ap-northeast-1',
        'defaultQueueUrl' => getenv('SQS_QUEUE_URL'),
        'queueUrlMap' => [
            'orders' => getenv('SQS_ORDERS_QUEUE_URL'),
        ],
        'visibilityTimeout' => 60,
        'deleteOnFail' => false,
    ],
],
```

Or by hand:

```php
$driver = new \Irice\QueueLite\Driver\SqsDriver(
    new Aws\Sqs\SqsClient(['region' => 'ap-northeast-1', 'version' => 'latest']),
    queueUrlMap: ['orders' => $ordersUrl],
    defaultQueueUrl: $defaultUrl,
    visibilityTimeout: 60,
);
```

Queue URLs are resolved from `queueUrlMap[name]`, then the name itself if it is a URL, then `queueUrlPrefix + name`, then `defaultQueueUrl`. Credentials come from the AWS SDK default provider chain.

- Configure a **redrive policy** with a dead-letter queue and a `maxReceiveCount` equal to or slightly above the job's `maxAttempts`.
- With the default `deleteOnFail: false` a failed message is left in place; SQS moves it to the DLQ once `maxReceiveCount` is exceeded.
- Attempts come from `ApproximateReceiveCount`; `maxAttempts` travels in the message body.
- FIFO queues (`.fifo`) do not support per-message delays, so the delay is skipped; `MessageGroupId` defaults to the job name.

## Logging

Events are logged with these messages (and a context array) to the PSR-3 logger:

| Message | Level |
| --- | --- |
| `queue.job.start`, `queue.job.ack` | info |
| `queue.job.retry` | warning |
| `queue.job.failed` | error |
| `queue.worker.start`, `queue.worker.stop`, `queue.worker.exit`, `queue.worker.signal` | info |
| `queue.worker.error` (driver or infrastructure error) | error |
| `queue.db.reservation_lost`, `queue.sqs.reservation_lost`, `queue.sqs.fifo_options_ignored` | warning |
| `queue.db.skip_locked_unavailable` | info |
| `queue.sqs.job_failed` | error |

## Testing your application

Bind `DriverInterface` to `InMemoryDriver` and assert on `pushed()`, or use the `sync` driver to run handlers inline.

## Development

```bash
composer install
composer check   # PHPStan (level 8) + PHPUnit

# with real databases
QUEUE_LITE_PGSQL_DSN='pgsql:host=127.0.0.1;dbname=queuetest' \
QUEUE_LITE_PGSQL_USER=queuetest QUEUE_LITE_PGSQL_PASSWORD=secret \
QUEUE_LITE_MYSQL_DSN='mysql:host=127.0.0.1;dbname=queuetest' \
QUEUE_LITE_MYSQL_USER=queuetest QUEUE_LITE_MYSQL_PASSWORD=secret \
vendor/bin/phpunit
```

```
config/        yiisoft/config definitions (params / common / console)
database/      schema.pgsql.sql, schema.mysql.sql
migrations/    yiisoft/db-migration migration
src/
  Console/     queue:work, queue:run, queue:failed, queue:retry
  Contract/    interfaces (DriverInterface, QueueInterface, TouchableDriverInterface, ...)
  Driver/      DbDriver, SqsDriver, SyncDriver, InMemoryDriver
  Handler/     ContainerHandlerResolver
  Message/     JobEnvelope, PushOptions, JsonPayloadSerializer
  Retry/       ExponentialBackoffStrategy
  Support/     SystemClock, IdGenerator
  Worker/      Worker, WorkerOptions
  Queue.php
tests/
```

See [CHANGELOG.md](CHANGELOG.md) for release notes.

## License

MIT
