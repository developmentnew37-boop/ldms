<?php

return [

    'queue' => env('CAMPAIGN_DELETION_QUEUE', 'campaign-deletion'),

    /*
    | Soft deadline inside each job is timeout - 5s. Run workers with --timeout
    | greater than this value, prefer multiple workers for large domain counts,
    | and restart Horizon after deploy.
    */
    'job_timeout_seconds' => (int) env('CAMPAIGN_DELETION_JOB_TIMEOUT', 60),

    'http_connect_timeout_seconds' => (int) env('CAMPAIGN_DELETION_HTTP_CONNECT_TIMEOUT', 3),

    'http_timeout_seconds' => (int) env('CAMPAIGN_DELETION_HTTP_TIMEOUT', 15),

    'max_send_attempts' => (int) env('CAMPAIGN_DELETION_MAX_SEND_ATTEMPTS', 5),

    /*
    | Selected link remove/update: attempts per site row (soft + host pressure).
    */
    'link_operation_max_send_attempts' => (int) env('CAMPAIGN_DELETION_LINK_OPS_MAX_SEND_ATTEMPTS', 3),

    /*
    | Max URLs per DELETE /api/hidden-links/by-url request when wiping selected links.
    */
    'link_url_chunk_size' => (int) env('CAMPAIGN_DELETION_LINK_URL_CHUNK_SIZE', 100),

    'queue_tries' => (int) env('CAMPAIGN_DELETION_QUEUE_TRIES', 100),

    'soft_transient_backoff' => [60, 120, 300, 600],

    'host_pressure_backoff' => [300, 600, 1200, 1800],

    /*
    | Soft gaps between link-ops attempts (max 3 attempts → at most two delays).
    */
    'link_operation_soft_transient_backoff' => [60, 120],

    /*
    | Fixed delay after 429/503 for selected link remove/update.
    */
    'link_operation_host_pressure_delay_seconds' => (int) env('CAMPAIGN_DELETION_LINK_OPS_HOST_PRESSURE_DELAY', 1800),

];
