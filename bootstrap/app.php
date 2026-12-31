<?php

use App\Http\Middleware\AuthenticateWebhookSecret;
use App\Http\Middleware\EnsureConfirmedLogin;
use App\Http\Middleware\RedirectAuthenticated;
use App\Http\Middleware\RequirePendingOtp;
use App\Http\Middleware\RequirePendingVerification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('queue:prune-failed --hours=168')->daily();
        $schedule->command('horizon:snapshot')->everyFiveMinutes();
        $schedule->command('broadcasts:recover')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('distribution:recover')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->onOneServer();
        $schedule->command('batches:auto-retry-partial')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('campaigns:auto-retry-partial')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('wp-batches:auto-retry-partial')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();
        $schedule->command('webhooks:rotate-secrets')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'guest' => RedirectAuthenticated::class,
            'pending.verification' => RequirePendingVerification::class,
            'pending.otp' => RequirePendingOtp::class,
            'confirmed' => EnsureConfirmedLogin::class,
            'webhook.secret' => AuthenticateWebhookSecret::class,
        ]);

        $middleware->preventRequestForgery(except: [
            'webhooks/domains',
            'webhooks/secret',
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('webhooks/*') || $request->expectsJson(),
        );

        $exceptions->render(function (InvalidSignatureException $exception, Request $request) {
            $message = 'This link is invalid or has expired.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            return response()->view('auth.link-invalid', [
                'message' => $message,
            ], 403);
        });
    })->create();
