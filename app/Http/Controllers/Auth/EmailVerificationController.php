<?php

namespace App\Http\Controllers\Auth;

use App\Auth\PendingLogin;
use App\Http\AuthResponse;
use App\Http\Controllers\Controller;
use App\Mail\LoginOtp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class EmailVerificationController extends Controller
{
    public function __construct(private PendingLogin $pendingLogin) {}

    public function notice(): View
    {
        $user = $this->pendingLogin->user();

        return view('auth.verify-email', [
            'emailVerified' => $user instanceof User && $user->hasVerifiedEmail(),
        ]);
    }

    public function resend(): JsonResponse
    {
        $user = $this->pendingLogin->user();

        if (! $user instanceof User) {
            $this->pendingLogin->forget();

            return AuthResponse::to('Sign in to continue.', route('login'), 401);
        }

        if ($user->hasVerifiedEmail()) {
            return AuthResponse::message('This email is already confirmed.');
        }

        $key = 'verification-resend:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, 1)) {
            return AuthResponse::message('Wait a minute before requesting another email.', 429);
        }

        RateLimiter::hit($key, 60);
        $user->sendEmailVerificationNotification();

        return AuthResponse::message('We sent another confirmation email.');
    }

    public function continueSignIn(): JsonResponse
    {
        $user = $this->pendingLogin->user();

        if (! $user instanceof User) {
            $this->pendingLogin->forget();

            return AuthResponse::to('Sign in to continue.', route('login'), 401);
        }

        if (! $user->hasVerifiedEmail()) {
            return AuthResponse::message('Confirm the email before continuing.', 422);
        }

        $code = $this->pendingLogin->issueCode($user);
        Mail::to($user)->send(new LoginOtp($code));

        return AuthResponse::to('Enter the code we sent.', route('otp.show'));
    }

    public function show(int $id, string $hash): View
    {
        $user = $this->userFromLink($id, $hash);

        return view('auth.confirm-email', [
            'emailVerified' => $user->hasVerifiedEmail(),
        ]);
    }

    public function confirm(int $id, string $hash): JsonResponse
    {
        $user = $this->userFromLink($id, $hash);

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return AuthResponse::message('Email confirmed. Return to the sign-in window and continue.');
    }

    private function userFromLink(int $id, string $hash): User
    {
        $user = User::query()->find($id);

        if (! $user instanceof User || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            throw new InvalidSignatureException;
        }

        return $user;
    }
}
