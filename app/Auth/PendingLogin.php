<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class PendingLogin
{
    public const USER_ID = 'pending_user_id';

    public const EXPIRES_AT = 'pending_expires_at';

    public const OTP_HASH = 'otp_hash';

    public const OTP_EXPIRES_AT = 'otp_expires_at';

    public const OTP_ATTEMPTS = 'otp_attempts';

    public const PASSWORD_FINGERPRINT = 'password_fingerprint';

    public const REMEMBER = 'pending_remember';

    /**
     * @var list<string>
     */
    public const KEYS = [
        self::USER_ID,
        self::EXPIRES_AT,
        self::OTP_HASH,
        self::OTP_EXPIRES_AT,
        self::OTP_ATTEMPTS,
        self::PASSWORD_FINGERPRINT,
        self::REMEMBER,
    ];

    public function begin(User $user): void
    {
        $this->forget();
        session()->regenerate();

        session()->put([
            self::USER_ID => $user->getKey(),
            self::EXPIRES_AT => now()->addMinutes(60)->getTimestamp(),
        ]);
    }

    public function issueCode(User $user): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        session()->put([
            self::OTP_HASH => Hash::make($code),
            self::OTP_EXPIRES_AT => now()->addMinutes(10)->getTimestamp(),
            self::OTP_ATTEMPTS => 0,
            self::PASSWORD_FINGERPRINT => $this->fingerprint($user),
        ]);

        return $code;
    }

    public function user(): ?User
    {
        $id = session(self::USER_ID);
        $expiresAt = session(self::EXPIRES_AT);

        if (! is_numeric($id) || ! is_numeric($expiresAt) || (int) $expiresAt < now()->getTimestamp()) {
            return null;
        }

        return User::query()->find((int) $id);
    }

    public function hasLiveChallenge(User $user): bool
    {
        $expiresAt = session(self::OTP_EXPIRES_AT);
        $fingerprint = session(self::PASSWORD_FINGERPRINT);
        $hash = session(self::OTP_HASH);

        return is_string($hash)
            && $hash !== ''
            && is_numeric($expiresAt)
            && (int) $expiresAt >= now()->getTimestamp()
            && is_string($fingerprint)
            && hash_equals($this->fingerprint($user), $fingerprint);
    }

    public function codeMatches(string $code): bool
    {
        $hash = session(self::OTP_HASH);

        return is_string($hash) && $hash !== '' && Hash::check($code, $hash);
    }

    public function recordMiss(): bool
    {
        $attempts = (int) session(self::OTP_ATTEMPTS, 0) + 1;
        session([self::OTP_ATTEMPTS => $attempts]);

        return $attempts >= 5;
    }

    public function remember(bool $remember): void
    {
        session([self::REMEMBER => $remember]);
    }

    public function wantsRemember(): bool
    {
        return session(self::REMEMBER) === true;
    }

    public function fingerprint(User $user): string
    {
        return hash('sha256', $user->password);
    }

    public function forget(): void
    {
        session()->forget(self::KEYS);
    }
}
