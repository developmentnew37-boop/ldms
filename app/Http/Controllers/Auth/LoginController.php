<?php

namespace App\Http\Controllers\Auth;

use App\Auth\PendingLogin;
use App\Http\AuthResponse;
use App\Http\Controllers\Controller;
use App\Mail\LoginOtp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function __construct(private PendingLogin $pendingLogin) {}

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $key = $this->throttleKey($credentials['email'], $request->ip() ?? '');

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return AuthResponse::message('Too many sign-in attempts. Try again in a minute.', 429);
        }

        $user = User::query()->where('email', $credentials['email'])->first();
        $hash = $user instanceof User ? $user->password : $this->dummyPasswordHash();
        $passwordMatches = Hash::check($credentials['password'], $hash);

        if (! $user instanceof User || ! $passwordMatches) {
            RateLimiter::hit($key, 60);

            return AuthResponse::message('These credentials do not match our records.', 422);
        }

        if ($user->isDisabled()) {
            RateLimiter::hit($key, 60);

            return AuthResponse::message('This account has been deactivated. Contact an administrator.', 422);
        }

        RateLimiter::clear($key);
        $this->pendingLogin->begin($user);
        $this->pendingLogin->remember($request->boolean('remember'));

        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();

            return AuthResponse::to(
                'Check your email to confirm this address.',
                route('verification.notice'),
            );
        }

        $code = $this->pendingLogin->issueCode($user);
        Mail::to($user)->send(new LoginOtp($code));

        return AuthResponse::to('Enter the code we sent.', route('otp.show'));
    }

    private function throttleKey(string $email, string $ip): string
    {
        return Str::transliterate(Str::lower($email).'|'.$ip);
    }

    private function dummyPasswordHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('not-the-password');
    }
}
