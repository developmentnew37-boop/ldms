<?php

namespace App\Providers;

use App\Domains\DnsHostResolver;
use App\Domains\HostResolver;
use App\Models\User;
use App\Observers\UserObserver;
use App\Support\AppSettings;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The Lucide package would otherwise claim <x-icon>, which this app uses as its own icon map.
        config(['blade-icons.components.default' => '']);
        $this->app->bind(HostResolver::class, DnsHostResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        AppSettings::applyOverrides();
        User::observe(UserObserver::class);

        if ($this->app->runningInConsole()) {
            DevCommands::artisan('reverb:start', 'reverb');
            DevCommands::artisan('schedule:work', 'schedule');

            // Horizon already excludes the default queue listener, but except() replaces
            // the list, so Windows must exclude both Horizon and queue together.
            if (PHP_OS_FAMILY === 'Windows') {
                DevCommands::except('queue', 'horizon');
            }
        }
    }
}
