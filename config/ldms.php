<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default batch chunk size
    |--------------------------------------------------------------------------
    |
    | Used when opening the new-batch form. Overridable from Settings.
    |
    */

    'default_chunksize' => (int) env('LDMS_DEFAULT_CHUNKSIZE', 100),

    /*
    |--------------------------------------------------------------------------
    | Domain recheck-all sync threshold
    |--------------------------------------------------------------------------
    |
    | Matching domain counts at or below this value are queued synchronously
    | in the HTTP request so the list can refresh into "checking" immediately.
    | Larger sets dispatch a filter-snapshot background job instead.
    |
    */

    'domain_recheck_sync_max' => (int) env('LDMS_DOMAIN_RECHECK_SYNC_MAX', 500),

    /*
    |--------------------------------------------------------------------------
    | Scheduled auto-retry
    |--------------------------------------------------------------------------
    |
    | Times use config('app.timezone'). Off stops only the scheduled run;
    | the admin Retry partial batches button still works.
    |
    */

    'auto_retry_enabled' => true,

    'auto_retry_at' => '00:00',

    'auto_retry_batch_limit' => 10,

    'auto_retry_max_pending_jobs' => 25,

    'auto_retry_max_pending_deletion_jobs' => 25,

    /*
    |--------------------------------------------------------------------------
    | Webhook secret rotation
    |--------------------------------------------------------------------------
    |
    | Hours between mandatory webhook secret rotations. Overridable from Settings.
    |
    */

    'webhook_rotate_hours' => 24,

];
