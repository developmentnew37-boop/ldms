<?php

namespace App\Http\Middleware;

use App\Auth\PendingLogin;
use App\Http\AuthResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePendingVerification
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

        if ($this->pendingLogin->user() === null) {
            $this->pendingLogin->forget();

            return AuthResponse::away($request, 'Sign in to continue.', route('login'), 401);
        }

        return $next($request);
    }
}
