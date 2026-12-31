<?php

return [

    'queue' => env('WP_DISTRIBUTION_QUEUE', 'wp-distribution'),

    /*
    |--------------------------------------------------------------------------
    | Group concurrency
    |--------------------------------------------------------------------------
    |
    | A WP group maps to shared hosting. At most this many WP domains from the
    | same group may post links at the same time across all workers and batches.
    |
    */

    'max_concurrent_per_group' => (int) env('WP_DISTRIBUTION_MAX_PER_GROUP', 5),

    /*
    |--------------------------------------------------------------------------
    | Soft run budget (seconds)
    |--------------------------------------------------------------------------
    |
    | Each DistributeWpBatchToDomain run posts pending chunks until this budget
    | is reached, then releases the group slot and re-queues. Keeps the job
    | under the worker timeout and queue retry_after.
    |
    */

    'run_budget_seconds' => (int) env('WP_DISTRIBUTION_RUN_BUDGET', 90),

    /*
    |--------------------------------------------------------------------------
    | Job / HTTP timing
    |--------------------------------------------------------------------------
    */

    'job_timeout_seconds' => (int) env('WP_DISTRIBUTION_JOB_TIMEOUT', 120),

    'http_connect_timeout_seconds' => (int) env('WP_DISTRIBUTION_HTTP_CONNECT_TIMEOUT', 3),

    'http_timeout_seconds' => (int) env('WP_DISTRIBUTION_HTTP_TIMEOUT', 15),

    /*
    |--------------------------------------------------------------------------
    | Send attempts (tracked on wp_batch_domains.attempts)
    |--------------------------------------------------------------------------
    |
    | Laravel queue $tries stays high so group-slot waits do not burn the
    | real send budget. Only HTTP / host-pressure failures increment attempts.
    |
    */

    'max_send_attempts' => (int) env('WP_DISTRIBUTION_MAX_SEND_ATTEMPTS', 5),

    'queue_tries' => (int) env('WP_DISTRIBUTION_QUEUE_TRIES', 100),

    /*
    |--------------------------------------------------------------------------
    | Backoff delays (seconds) between send attempts
    |--------------------------------------------------------------------------
    */

    'soft_transient_backoff' => [60, 120, 300, 600],

    'host_pressure_backoff' => [300, 600, 1200, 1800],

    'continue_release_seconds' => (int) env('WP_DISTRIBUTION_CONTINUE_RELEASE', 2),

    /*
    |--------------------------------------------------------------------------
    | Group slot lock TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | Slightly above one run budget so a dead worker cannot hold a slot forever.
    |
    */

    'group_slot_ttl_seconds' => (int) env('WP_DISTRIBUTION_GROUP_SLOT_TTL', 150),

];
