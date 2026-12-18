# Changelog

本專案遵循 [Semantic Versioning](https://semver.org/lang/zh-TW/)。公開 API（`src/Contract` 介面、各 driver 與 `Queue`、`Worker` 的公開方法、設定參數）的破壞性變更只會出現在主版號更新。

## [Unreleased]

- 更新 Packagist 上的套件描述，補上 `homepage`。
- README：移除發佈到 Packagist 之前的 VCS repository 安裝說明，加上 Packagist 版本、PHP 版本與授權徽章。

## [1.0.0] - 2026-12-19

首次發佈。

### Driver

- `DbDriver`（yiisoft/db 1.x／2.x）
  - PostgreSQL：單一 SQL `UPDATE ... FOR UPDATE SKIP LOCKED ... RETURNING *` 原子取件，payload 以 JSONB 儲存
  - MySQL 8.0+／MariaDB 10.6+：交易內 `SELECT ... FOR UPDATE SKIP LOCKED` 取件，依伺服器版本自動判斷；更舊的版本與 SQLite 使用條件式 UPDATE
  - 延遲工作、visibility timeout 過期回收、失敗工作表（保留 `max_attempts`），可列出、重試、刪除、清空
- `SqsDriver`：long polling、延遲（最長 900 秒）、FIFO 佇列（`MessageGroupId`／`MessageDeduplicationId`）、交給 SQS redrive／DLQ 處理最終失敗
- `SyncDriver`：push 時立即在同一行程執行
- `InMemoryDriver`：給應用程式測試用，提供 `pushed()`、`acked()`、`released()`、`failed()`、`pending()`

### 佇列與 Worker

- `Queue`：`push()`、`pushJob()`、`later()`、`touch()`；`PushOptions` 可指定佇列、延遲、最大嘗試次數與 SQS FIFO 選項
- Heartbeat：`QueueInterface::touch()`／`TouchableDriverInterface` 讓長時間工作延長保留；保留權遺失時回傳 `false`
- 保留權防護：以 `(id, attempts)` 辨識一次保留，過期的舊 worker 無法 ack／release／fail／touch 已被他人接手的工作
- `Worker`：成功 ack、失敗依指數退避重試（可設 jitter）、達上限判定失敗；找不到 handler 的工作直接判定失敗；支援 max-jobs、max-time、記憶體上限、long-poll wait，SIGTERM／SIGINT 時做完目前工作才結束
- `ContainerHandlerResolver`：由 PSR-11 容器依對照表或類別名稱解析 handler
- PSR-3 日誌事件（`queue.*`）

### 整合

- Console 指令：`queue:work`、`queue:run`、`queue:failed`、`queue:retry`
- `yiisoft/config` 設定（params 群組 `irice/queue-lite`）
- Migration（PostgreSQL、MySQL／MariaDB、SQLite）與 `database/schema.pgsql.sql`、`database/schema.mysql.sql`

### 品質

- PHPStan level 8
- GitHub Actions CI：PHP 8.3／8.4／8.5、最低與最高相依版本、SQLite、PostgreSQL 16、MariaDB 10.11／11.4、MySQL 8.4

[Unreleased]: https://github.com/iridance/queue-lite/compare/v1.0.0...main
[1.0.0]: https://github.com/iridance/queue-lite/releases/tag/v1.0.0
