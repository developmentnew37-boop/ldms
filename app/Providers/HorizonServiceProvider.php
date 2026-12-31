<?php

namespace App\Providers;

use App\Console\Commands\StartHorizonCommand;
use App\Models\User;
use App\Support\AccountAccess;
use App\Support\HorizonInstanceLock;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Console\HorizonCommand;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HorizonCommand::class, StartHorizonCommand::class);
        $this->app->bind(HorizonInstanceLock::class, fn (): HorizonInstanceLock => new HorizonInstanceLock(storage_path('framework/horizon.lock')));
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            Event::listen([MasterSupervisorLooped::class, SupervisorLooped::class], fn () => $this->releaseIdleConnections());
        }
    }

    /**
     * Supervisors only manage workers, so they should not hold the connection opened at boot.
     */
    private function releaseIdleConnections(): void
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection instanceof Connection && $connection->getRawPdo() !== null && $connection->transactionLevel() === 0) {
                $connection->disconnect();
            }
        }
    }

    /**
     * Configure Horizon authorization for every environment, including local.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(function (Request $request): bool {
            return Gate::check('viewHorizon', [$request->user()]);
        });
    }

    /**
     * Register the Horizon gate.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function (?User $user): bool {
            return $user instanceof User
                && ! $user->isDisabled()
                && AccountAccess::managesAccounts($user);
        });
    }
}
