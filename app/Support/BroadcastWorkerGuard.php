<?php

namespace App\Support;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Hard limits for long-running broadcast queue workers.
 */
class BroadcastWorkerGuard
{
    private const STATEMENT_TIMEOUT_MS = 15000;

    private static bool $listening = false;

    public static function arm(?Job $job): void
    {
        if ($job === null || in_array(config('queue.connections.'.$job->getConnectionName().'.driver'), [null, 'sync', 'deferred'], true)) {
            return;
        }

        // Laravel's PHP alarm handler cannot run while libpq blocks on a read.
        // The default OS action kills the process; Laravel reinstalls its handler for the next job.
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGALRM, SIG_DFL);
        }

        if (! self::$listening) {
            self::$listening = true;
            Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $event) => self::limitStatements($event->connection));
        }

        self::limitStatements(DB::connection());
    }

    private static function limitStatements(Connection $connection): void
    {
        if ($connection->getDriverName() === 'pgsql') {
            $connection->statement('SET statement_timeout = '.self::STATEMENT_TIMEOUT_MS);
        }
    }
}
