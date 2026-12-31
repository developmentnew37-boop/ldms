<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web', 'auth', 'confirmed'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
        'redis:batch-distribution' => 60,
        'redis:batch-deletion' => 60,
        'redis:broadcasts' => 60,
        'redis:domain-connections' => 60,
        'redis:domain-imports' => 60,
        'redis:campaign-default' => 60,
        'redis:campaign-distribution' => 60,
        'redis:campaign-deletion' => 60,
        'redis:campaign-broadcasts' => 60,
        'redis:campaign-connections' => 60,
        'redis:campaign-imports' => 60,
        'redis:wp-default' => 60,
        'redis:wp-distribution' => 60,
        'redis:wp-deletion' => 60,
        'redis:wp-broadcasts' => 60,
        'redis:wp-connections' => 60,
        'redis:wp-imports' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 10,
        'pending' => 60,
        'completed' => 10,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-default' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-batch-distribution' => [
            'connection' => 'redis',
            'queue' => ['batch-distribution'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-batch-deletion' => [
            'connection' => 'redis',
            'queue' => ['batch-deletion'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-broadcasts' => [
            'connection' => 'redis',
            'queue' => ['broadcasts'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 2,
            'timeout' => 30,
            'sleep' => 1,
            'nice' => 0,
        ],
        'supervisor-domain-connections' => [
            'connection' => 'redis',
            'queue' => ['domain-connections'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-domain-imports' => [
            'connection' => 'redis',
            'queue' => ['domain-imports'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-campaign-default' => [
            'connection' => 'redis',
            'queue' => ['campaign-default'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-campaign-distribution' => [
            'connection' => 'redis',
            'queue' => ['campaign-distribution'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-campaign-deletion' => [
            'connection' => 'redis',
            'queue' => ['campaign-deletion'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-campaign-broadcasts' => [
            'connection' => 'redis',
            'queue' => ['campaign-broadcasts'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 2,
            'timeout' => 30,
            'sleep' => 1,
            'nice' => 0,
        ],
        'supervisor-campaign-connections' => [
            'connection' => 'redis',
            'queue' => ['campaign-connections'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-campaign-imports' => [
            'connection' => 'redis',
            'queue' => ['campaign-imports'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-wp-default' => [
            'connection' => 'redis',
            'queue' => ['wp-default'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-wp-distribution' => [
            'connection' => 'redis',
            'queue' => ['wp-distribution'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-wp-deletion' => [
            'connection' => 'redis',
            'queue' => ['wp-deletion'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-wp-broadcasts' => [
            'connection' => 'redis',
            'queue' => ['wp-broadcasts'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 2,
            'timeout' => 30,
            'sleep' => 1,
            'nice' => 0,
        ],
        'supervisor-wp-connections' => [
            'connection' => 'redis',
            'queue' => ['wp-connections'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
        'supervisor-wp-imports' => [
            'connection' => 'redis',
            'queue' => ['wp-imports'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 512,
            'tries' => 1,
            'timeout' => 630,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-batch-distribution' => [
                'maxProcesses' => 2,
            ],
        ],

        'local' => [
            'supervisor-batch-distribution' => [
                'maxProcesses' => 8,
            ],
            'supervisor-batch-deletion' => [
                'maxProcesses' => 8,
            ],
            'supervisor-broadcasts' => [
                'maxProcesses' => 2,
            ],
            'supervisor-domain-connections' => [
                'maxProcesses' => 3,
            ],
            'supervisor-campaign-distribution' => [
                'maxProcesses' => 8,
            ],
            'supervisor-campaign-deletion' => [
                'maxProcesses' => 8,
            ],
            'supervisor-campaign-broadcasts' => [
                'maxProcesses' => 2,
            ],
            'supervisor-campaign-connections' => [
                'maxProcesses' => 3,
            ],
            'supervisor-wp-distribution' => [
                'maxProcesses' => 8,
            ],
            'supervisor-wp-deletion' => [
                'maxProcesses' => 8,
            ],
            'supervisor-wp-broadcasts' => [
                'maxProcesses' => 2,
            ],
            'supervisor-wp-connections' => [
                'maxProcesses' => 3,
            ],
        ],

        'testing' => [
            'supervisor-batch-distribution' => [
                'maxProcesses' => 1,
            ],
            'supervisor-campaign-distribution' => [
                'maxProcesses' => 1,
            ],
            'supervisor-wp-distribution' => [
                'maxProcesses' => 1,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
