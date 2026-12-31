<?php

return [

    /*
    | Campaign auto-retry uses these defaults. The Settings page continues to
    | control Link batch auto-retry only.
    */

    'enabled' => (bool) env('CAMPAIGN_AUTO_RETRY_ENABLED', true),

    'at' => env('CAMPAIGN_AUTO_RETRY_AT', '00:00'),

    'campaign_limit' => (int) env('CAMPAIGN_AUTO_RETRY_LIMIT', 10),

    'max_pending_jobs' => (int) env('CAMPAIGN_AUTO_RETRY_MAX_PENDING_JOBS', 25),

    'max_pending_deletion_jobs' => (int) env('CAMPAIGN_AUTO_RETRY_MAX_PENDING_DELETION_JOBS', 25),

];
