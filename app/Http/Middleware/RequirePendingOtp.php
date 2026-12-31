<?php

namespace App\Http\Middleware;

use App\Auth\PendingLogin;
use App\Http\AuthResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePendingOtp
{
    public function __construct(private PendingLogin $pendingLogin) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            return AuthResponse::away($request, 'You are already signed in.', route('admin.dashboard'));
        }

        $user = $this->pendingLogin->user();

        if ($user === null || ! $user->hasVerifiedEmail() || ! $this->pendingLogin->hasLiveChallenge($user)) {
            $this->pendingLogin->forget();

            return AuthResponse::away(
                $request,
                'That code is no longer valid. Sign in again.',
                route('login'),
                401,
            );
        }

        return $next($request);
    }
}
