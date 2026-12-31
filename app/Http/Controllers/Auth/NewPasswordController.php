<?php

namespace App\Http\Controllers\Auth;

use App\Http\AuthResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    public function requestForm(): View
    {
        return view('auth.forgot-password');
    }

    public function email(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        Password::sendResetLink(['email' => $data['email']]);

        return AuthResponse::message('If that account exists, we sent a reset link.');
    }

    public function create(Request $request, string $token): View|Response
    {
        $email = $request->string('email')->toString();
        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User || ! Password::broker()->tokenExists($user, $token)) {
            return response()->view('auth.link-invalid', [
                'message' => 'This link is invalid or has expired.',
            ], 403);
        }

        return view('auth.reset-password', [
            'token' => $token,
            'email' => $email,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset(
            $data,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return AuthResponse::message('This reset link is invalid or has expired.', 422);
        }

        return AuthResponse::to(
            'Password saved. Sign in with the new password.',
            route('login'),
        );
    }
}
