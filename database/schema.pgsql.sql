-- queue-lite: PostgreSQL schema for the DB driver.
-- Timestamps are Unix epoch seconds (BIGINT).

CREATE TABLE IF NOT EXISTS queue_jobs (
    id BIGSERIAL PRIMARY KEY,
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload JSONB NOT NULL DEFAULT '{}'::jsonb,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    available_at BIGINT NOT NULL,
    reserved_at BIGINT NULL,
    created_at BIGINT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_queue_jobs_reserve
    ON queue_jobs (queue, available_at, reserved_at);

CREATE TABLE IF NOT EXISTS queue_failed_jobs (
    id BIGSERIAL PRIMARY KEY,
    queue VARCHAR(128) NOT NULL DEFAULT 'default',
    job_name VARCHAR(255) NOT NULL,
    payload JSONB NOT NULL DEFAULT '{}'::jsonb,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    exception TEXT NULL,
    failed_at BIGINT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_queue_failed_jobs_queue
    ON queue_failed_jobs (queue, failed_at DESC);
