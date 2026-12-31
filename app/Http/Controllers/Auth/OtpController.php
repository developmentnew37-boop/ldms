<?php

namespace App\Http\Controllers\Auth;

use App\Auth\PendingLogin;
use App\Http\AuthResponse;
use App\Http\Controllers\Controller;
use App\Mail\LoginOtp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class OtpController extends Controller
{
    public function __construct(private PendingLogin $pendingLogin) {}

    public function show(): View
    {
        return view('auth.otp');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'digits:6'],
        ]);

        $user = $this->pendingLogin->user();

        if ($user === null || ! $this->pendingLogin->hasLiveChallenge($user)) {
            $this->pendingLogin->forget();

            return AuthResponse::to(
                'That code is no longer valid. Sign in again.',
                route('login'),
                422,
            );
        }

        if (! $this->pendingLogin->codeMatches($data['code'])) {
            if ($this->pendingLogin->recordMiss()) {
                $this->pendingLogin->forget();

                return AuthResponse::to(
                    'Too many incorrect codes. Sign in again.',
                    route('login'),
                    422,
                );
            }

            return AuthResponse::message('That code is incorrect.', 422);
        }

        $remember = $this->pendingLogin->wantsRemember();

        Auth::login($user, $remember);
        $this->pendingLogin->forget();

        return AuthResponse::to('Signed in.', route('admin.dashboard'));
    }

    public function resend(): JsonResponse
    {
        $user = $this->pendingLogin->user();

        if ($user === null || ! $this->pendingLogin->hasLiveChallenge($user)) {
            $this->pendingLogin->forget();

            return AuthResponse::to(
                'That code is no longer valid. Sign in again.',
                route('login'),
                422,
            );
        }

        $key = 'otp-resend:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, 1)) {
            return AuthResponse::message('Wait a minute before requesting another code.', 429);
        }

        RateLimiter::hit($key, 60);
        $code = $this->pendingLogin->issueCode($user);
        Mail::to($user)->send(new LoginOtp($code));

        return AuthResponse::message('We sent a new code.');
    }
}
