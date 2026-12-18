-- queue-lite: MySQL 8.0+ / MariaDB 10.6+ schema for the DB driver.
-- Older versions work too, but without FOR UPDATE SKIP LOCKED concurrent workers may collide.
-- Timestamps are Unix epoch seconds (BIGINT).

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
