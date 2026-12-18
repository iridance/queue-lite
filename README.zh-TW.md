# queue-lite

[![CI](https://github.com/iridance/queue-lite/actions/workflows/ci.yml/badge.svg)](https://github.com/iridance/queue-lite/actions/workflows/ci.yml)
[![Latest Stable Version](https://img.shields.io/packagist/v/irice/queue-lite)](https://packagist.org/packages/irice/queue-lite)
[![PHP](https://img.shields.io/packagist/php-v/irice/queue-lite)](https://packagist.org/packages/irice/queue-lite)
[![License](https://img.shields.io/packagist/l/irice/queue-lite)](LICENSE)

[English](README.md) | 繁體中文

給 Yii3 與任何 PSR-11 應用程式使用的輕量佇列套件：資料庫（PostgreSQL、MySQL、MariaDB、SQLite）與 AWS SQS driver、常駐 worker、Symfony Console 指令，以及 `yiisoft/config` 自動設定。不需要 middleware 堆疊，也不需要額外的基礎設施。

- 資料庫上用 `FOR UPDATE SKIP LOCKED` 讓多個 worker 同時取件（不需要 mutex、不需要 Redis）
- 指數退避重試、失敗工作表，以及 `queue:failed`／`queue:retry` 指令
- 長時間工作可用 heartbeat（`touch()`）延長保留；過期的舊 worker 不可能 ack 到別人的工作
- 送達保證為 at-least-once，handler 請設計成可重複執行（idempotent）

## 需求

| | 版本 |
| --- | --- |
| PHP | 8.3+ |
| `yiisoft/db` | ^1.0 \|\| ^2.0（CI 測試 2.x） |
| `symfony/console` | ^6.4 \|\| ^7.0 |
| PostgreSQL | 9.5+（`SKIP LOCKED`）；CI 測試 16 |
| MySQL／MariaDB | MySQL 8.0+／MariaDB 10.6+ 支援 `SKIP LOCKED`；更舊的版本可用，但走較慢的備案路徑。CI 測試 MySQL 8.4、MariaDB 10.11 與 11.4 |
| AWS SQS | `aws/aws-sdk-php` ^3.300 |

## 安裝

```bash
composer require irice/queue-lite

# 加上你資料庫對應的 yiisoft/db 驅動（應用程式通常已經裝了）
composer require yiisoft/db-pgsql   # 或 yiisoft/db-mysql、yiisoft/db-sqlite

# 只有用 SQS driver 才需要
composer require aws/aws-sdk-php
```

## Driver

| Driver | 用途 |
| --- | --- |
| `db` — `DbDriver` | 正式環境，直接用現有資料庫。支援延遲工作、過期保留回收、失敗工作儲存 |
| `sqs` — `SqsDriver` | AWS 上的正式環境。支援 long polling、最長 15 分鐘延遲、FIFO 佇列、DLQ |
| `sync` — `SyncDriver` | 本機開發：push 當下就在同一個行程執行 handler |
| `memory` — `InMemoryDriver` | 應用程式的測試：`pushed()`、`acked()`、`released()`、`failed()`、`pending()` |

## 設定

### 使用 yiisoft/config

套件透過 `extra.config-plugin` 提供三個設定群組：

- `params` → `config/params.php`（params 鍵為 `irice/queue-lite`）
- `common` → `config/common.php`（`DriverInterface`、`QueueInterface`、`HandlerResolverInterface`、`RetryStrategyInterface`、`Worker`）
- `console` → `config/console.php`（四個 console 指令）

在應用程式的 params 覆寫需要的設定即可：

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

容器裡有註冊 `Psr\Log\LoggerInterface` 時，worker 和 driver 會自動寫入日誌。

### 不使用 yiisoft/config

自己建立物件，或把 `config/common.php` 的定義複製到自己的 DI 設定：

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

把指令註冊到 Symfony Console Application：

```php
$application->addCommands([
    new \Irice\QueueLite\Console\QueueWorkCommand($worker),
    new \Irice\QueueLite\Console\QueueRunCommand($worker),
    new \Irice\QueueLite\Console\QueueFailedCommand($driver),
    new \Irice\QueueLite\Console\QueueRetryCommand($driver),
]);
```

## Job 與 Handler

一個工作由名稱和可轉成 JSON 的 payload 組成。可以直接用名稱推送，也可以推送 Job 物件：

```php
namespace App\Queue;

use Irice\QueueLite\Contract\JobHandlerInterface;
use Irice\QueueLite\Contract\NamedJobInterface;
use Irice\QueueLite\Message\JobEnvelope;

final readonly class SendWelcomeMail implements NamedJobInterface
{
    public function __construct(public int $userId) {}

    public function getJobName(): string { return 'mail.welcome'; }
    public function getQueue(): ?string { return 'mail'; } // null = 預設佇列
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
        $this->mailer->sendWelcome($job->userId); // 丟出例外就會重試
    }
}
```

沒有實作 `NamedJobInterface` 時，以 Job 的類別名稱當作工作名稱。

推送工作：

```php
use Irice\QueueLite\Contract\QueueInterface;
use Irice\QueueLite\Message\PushOptions;

$queue->pushJob(new SendWelcomeMail($userId));

$queue->push('order.paid', ['order_id' => $orderId], new PushOptions(queue: 'orders', maxAttempts: 5));

$queue->later(300, 'order.paid', ['order_id' => $orderId]); // 5 分鐘後才可執行
```

使用 `db` driver 時，在同一個資料庫連線的交易裡推送的工作，會和你的業務資料一起 commit 或 rollback。

**Handler 解析：**先查 `handlers` 對照表（工作名稱 → handler 類別，由容器建立）；找不到時，若工作名稱本身就是實作 `JobHandlerInterface` 的類別，就直接從容器取得。找不到 handler 的工作會直接判定失敗，不會重試。

**重試：**handler 丟出例外時，工作會在 `RetryStrategyInterface::delayFor()` 秒後重試（預設為指數退避），直到達到 `maxAttempts` 才判定失敗。

### 長時間工作（heartbeat）

工作被取走後，如果在 visibility timeout（DB 預設 300 秒、SQS 預設 60 秒）內沒有 ack，就會被視為遺失，交給其他 worker。執行時間較長的 handler 請定期呼叫 `touch()`：

```php
final class ImportCatalogHandler implements JobHandlerInterface
{
    public function __construct(private QueueInterface $queue, private CatalogImporter $importer) {}

    public function handle(JobEnvelope $envelope): void
    {
        foreach ($this->importer->batches($envelope->payload['file']) as $batch) {
            $this->importer->import($batch);

            // 從現在起再保留一個 visibility timeout（或指定秒數：touch($envelope, 600)）
            if (!$this->queue->touch($envelope)) {
                return; // 保留權已遺失，工作可能已被其他 worker 取走
            }
        }
    }
}
```

`touch()` 支援 DB、SQS（`ChangeMessageVisibility`，上限 12 小時）與 InMemory driver。sync driver 和未實作 `TouchableDriverInterface` 的自訂 driver 一律回傳 `true`。

## 執行 Worker

```bash
# 常駐 worker（supervisor、systemd、容器等）
php yii queue:work --queue=orders --sleep=3
php yii queue:work --queue=orders --max-jobs=1000 --max-time=3600 --memory=256
php yii queue:work --queue=orders --wait=20        # SQS long polling

# 處理完目前可執行的工作就結束（cron、排程）
php yii queue:run --queue=orders --max-time=50

# 失敗工作（DB driver）
php yii queue:failed [--queue=orders] [--limit=100]
php yii queue:retry <failed-id>
php yii queue:retry --all [--queue=orders]
```

`yii` 請換成你的 console 進入點。收到 SIGTERM／SIGINT 時（需要 `ext-pcntl`），worker 會做完目前的工作才結束。資料庫或網路錯誤會被記錄下來，暫停一下再重試，worker 不會因此停掉。

## 資料庫 Driver

### 資料表

可以執行內附的 migration（需要 `yiisoft/db-migration`）：

```php
// migration 設定
'sourceNamespaces' => ['App\\Migration', 'Irice\\QueueLite\\Migration'],
'sourcePaths' => [__DIR__ . '/../migrations', __DIR__ . '/../vendor/irice/queue-lite/migrations'],
```

它會依連線建立 PostgreSQL（JSONB）、MySQL／MariaDB（InnoDB、utf8mb4）或 SQLite 的資料表。也可以把 `migrations/M261219000000CreateQueueTables.php` 複製到自己的 migrations。

或直接執行 SQL：

```bash
psql "$DATABASE_URL" -f vendor/irice/queue-lite/database/schema.pgsql.sql
mysql your_db < vendor/irice/queue-lite/database/schema.mysql.sql
```

- `queue_jobs`：`id, queue, job_name, payload, attempts, max_attempts, available_at, reserved_at, created_at`，索引 `(queue, available_at, reserved_at)`
- `queue_failed_jobs`：`id, queue, job_name, payload, attempts, max_attempts, exception, failed_at`

時間欄位皆為 Unix epoch 秒（`BIGINT`）。

### 運作方式

- **取件：**PostgreSQL 用單一 SQL `UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED) RETURNING *`。MySQL 8.0+／MariaDB 10.6+ 在交易內用 `SELECT ... FOR UPDATE SKIP LOCKED` 鎖住下一筆（依伺服器版本自動判斷）。其他資料庫用交易加條件式 `UPDATE`：結果一定正確，但多個 worker 同時取件時可能撞在同一筆。
- **回收：**`reserved_at` 早於 `now - visibilityTimeout` 的工作可以再被取走。
- **保留權防護：**每次取件 `attempts` 都會加一，driver 以 `(id, attempts)` 辨識一次保留。保留過期、工作被別人接手後，舊 worker 的 ack／release／fail／touch 都不會生效，並記錄 `queue.db.reservation_lost`。
- **失敗工作**會保留原本的 `max_attempts`，`queue:retry` 重新排入時沿用同一個上限。

## SQS Driver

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

或手動建立：

```php
$driver = new \Irice\QueueLite\Driver\SqsDriver(
    new Aws\Sqs\SqsClient(['region' => 'ap-northeast-1', 'version' => 'latest']),
    queueUrlMap: ['orders' => $ordersUrl],
    defaultQueueUrl: $defaultUrl,
    visibilityTimeout: 60,
);
```

Queue URL 的解析順序：`queueUrlMap[名稱]` → 名稱本身就是 URL → `queueUrlPrefix + 名稱` → `defaultQueueUrl`。憑證使用 AWS SDK 預設的取得順序。

- 請設定 **Redrive policy**，指定 DLQ，`maxReceiveCount` 設成等於或略大於工作的 `maxAttempts`。
- 預設 `deleteOnFail: false`：失敗的訊息不會被刪除，超過 `maxReceiveCount` 後由 SQS 移到 DLQ。
- 嘗試次數取自 `ApproximateReceiveCount`，`maxAttempts` 則寫在訊息內容裡。
- FIFO 佇列（`.fifo`）不支援單則訊息延遲，所以會略過延遲設定；`MessageGroupId` 預設為工作名稱。

## 日誌

以下事件會以這些訊息（附帶 context 陣列）寫入 PSR-3 logger：

| 訊息 | 等級 |
| --- | --- |
| `queue.job.start`、`queue.job.ack` | info |
| `queue.job.retry` | warning |
| `queue.job.failed` | error |
| `queue.worker.start`、`queue.worker.stop`、`queue.worker.exit`、`queue.worker.signal` | info |
| `queue.worker.error`（driver 或基礎設施錯誤） | error |
| `queue.db.reservation_lost`、`queue.sqs.reservation_lost`、`queue.sqs.fifo_options_ignored` | warning |
| `queue.db.skip_locked_unavailable` | info |
| `queue.sqs.job_failed` | error |

## 在應用程式中測試

把 `DriverInterface` 綁定成 `InMemoryDriver`，再用 `pushed()` 驗證；或改用 `sync` driver 直接執行 handler。

## 開發

```bash
composer install
composer check   # PHPStan（level 8）+ PHPUnit

# 加上真實資料庫
QUEUE_LITE_PGSQL_DSN='pgsql:host=127.0.0.1;dbname=queuetest' \
QUEUE_LITE_PGSQL_USER=queuetest QUEUE_LITE_PGSQL_PASSWORD=secret \
QUEUE_LITE_MYSQL_DSN='mysql:host=127.0.0.1;dbname=queuetest' \
QUEUE_LITE_MYSQL_USER=queuetest QUEUE_LITE_MYSQL_PASSWORD=secret \
vendor/bin/phpunit
```

```
config/        yiisoft/config 定義（params / common / console）
database/      schema.pgsql.sql、schema.mysql.sql
migrations/    yiisoft/db-migration 遷移檔
src/
  Console/     queue:work、queue:run、queue:failed、queue:retry
  Contract/    介面（DriverInterface、QueueInterface、TouchableDriverInterface 等）
  Driver/      DbDriver、SqsDriver、SyncDriver、InMemoryDriver
  Handler/     ContainerHandlerResolver
  Message/     JobEnvelope、PushOptions、JsonPayloadSerializer
  Retry/       ExponentialBackoffStrategy
  Support/     SystemClock、IdGenerator
  Worker/      Worker、WorkerOptions
  Queue.php
tests/
```

版本紀錄請見 [CHANGELOG.md](CHANGELOG.md)。

## 授權

MIT
