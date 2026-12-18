<?php

declare(strict_types=1);

/**
 * Default parameters for irice/queue-lite.
 * Override any key in your application's params (yiisoft/config) under 'irice/queue-lite'.
 */
return [
    'irice/queue-lite' => [
        // 'db' | 'sqs' | 'sync' | 'memory'
        'driver' => getenv('QUEUE_DRIVER') ?: 'db',
        'defaultQueue' => 'default',
        'defaultMaxAttempts' => 3,

        'db' => [
            'jobsTable' => 'queue_jobs',
            'failedTable' => 'queue_failed_jobs',
            // Seconds after which a reserved job is considered stale and can be reserved again.
            'visibilityTimeout' => 300,
        ],

        'sqs' => [
            'region' => getenv('AWS_REGION') ?: 'ap-northeast-1',
            'version' => 'latest',
            // Optional custom endpoint (e.g. LocalStack).
            'endpoint' => getenv('SQS_ENDPOINT') ?: null,
            'defaultQueueUrl' => getenv('SQS_QUEUE_URL') ?: null,
            // Logical queue name => SQS queue URL.
            'queueUrlMap' => [],
            // Optional: URL = prefix . '/' . logical queue name.
            'queueUrlPrefix' => getenv('SQS_QUEUE_URL_PREFIX') ?: null,
            'visibilityTimeout' => 60,
            // false (default): leave failed messages for SQS redrive/DLQ. true: delete them.
            'deleteOnFail' => false,
        ],

        // job name => handler class (handler classes are resolved from the DI container).
        // Job names that are FQCNs implementing JobHandlerInterface are resolved directly.
        'handlers' => [],

        'retry' => [
            'baseDelay' => 5,
            'multiplier' => 2.0,
            'maxDelay' => 3600,
            'jitter' => 0.0,
        ],
    ],
];
