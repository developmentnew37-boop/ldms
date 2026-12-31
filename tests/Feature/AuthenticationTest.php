<?php

namespace Tests\Feature;

use App\Auth\PendingLogin;
use App\Mail\ConfirmEmail;
use App\Mail\LoginOtp;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->withCredentials();
    }

    public function test_login_requires_an_email_and_password(): void
    {
        $this->postJson(route('login.store'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_wrong_password_stays_a_guest_and_hides_whether_the_email_exists(): void
    {
        $user = User::factory()->create();

        $unknown = $this->postJson(route('login.store'), [
            'email' => 'missing@example.com',
            'password' => 'password',
        ]);

        $known = $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $unknown->assertUnprocessable()->assertJsonPath('message', 'These credentials do not match our records.');
        $known->assertJsonPath('message', $unknown->json('message'));
        $this->assertGuest();
        Mail::assertNothingSent();
    }

    public function test_too_many_password_attempts_are_throttled(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(route('login.store'), [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertStatus(429)->assertJsonPath('message', 'Too many sign-in attempts. Try again in a minute.');
    }

    public function test_verified_user_receives_a_code_and_the_right_code_opens_the_desk(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user);

        Mail::assertSent(LoginOtp::class);

        $response = $this->postAuth(route('otp.store'), ['code' => $code]);

        $response->assertOk()->assertJsonPath('redirect', route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);

        foreach (PendingLogin::KEYS as $key) {
            $response->assertSessionMissing($key);
        }
    }

    public function test_wrong_codes_are_rejected_and_the_fifth_clears_the_challenge(): void
    {
        $user = User::factory()->create();
        $wrong = $this->wrongCode($this->codeAfterLogin($user));

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $response = $this->postAuth(route('otp.store'), ['code' => $wrong]);

            $response->assertUnprocessable()->assertJsonPath('message', 'That code is incorrect.');
            $this->assertArrayNotHasKey('redirect', $response->json());
        }

        $this->postAuth(route('otp.store'), ['code' => $wrong])
            ->assertUnprocessable()
            ->assertJsonPath('redirect', route('login'));

        $this->getAuth(route('otp.show'))->assertRedirect(route('login'));
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user);

        $this->travel(11)->minutes();

        $this->postAuth(route('otp.store'), ['code' => $code])
            ->assertUnauthorized()
            ->assertJsonPath('redirect', route('login'));

        $this->assertGuest();
    }

    public function test_a_code_issued_before_a_password_change_is_rejected(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user);

        $user->forceFill(['password' => 'changed-password'])->save();

        $this->postAuth(route('otp.store'), ['code' => $code])
            ->assertUnauthorized()
            ->assertJsonPath('redirect', route('login'));

        $this->assertGuest();
    }

    public function test_unverified_user_sees_the_verification_screen_and_cannot_post_a_code(): void
    {
        $user = User::factory()->unverified()->create();

        $this->postAuth(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('redirect', route('verification.notice'));

        $this->getAuth(route('verification.notice'))
            ->assertOk()
            ->assertSee('Check your email');

        Mail::assertSent(ConfirmEmail::class);
        Mail::assertNotSent(LoginOtp::class);

        $this->postAuth(route('otp.store'), ['code' => '123456'])
            ->assertUnauthorized()
            ->assertJsonPath('redirect', route('login'));
    }

    public function test_refreshing_the_verification_screen_does_not_send_a_code(): void
    {
        $user = User::factory()->unverified()->create();
        $this->startUnverified($user);

        $this->getAuth(route('verification.notice'))->assertOk();

        Mail::assertNotSent(LoginOtp::class);
        Mail::assertSent(ConfirmEmail::class, 1);
    }

    public function test_continue_before_confirmation_stays_on_the_page(): void
    {
        $user = User::factory()->unverified()->create();
        $this->startUnverified($user);

        $this->postAuth(route('verification.continue'))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Confirm the email before continuing.');

        Mail::assertNotSent(LoginOtp::class);
    }

    public function test_signed_link_confirms_the_email_only_when_posted_and_does_not_sign_in(): void
    {
        $user = User::factory()->unverified()->create();
        $this->startUnverified($user);
        $url = $this->confirmationUrl();

        $this->getAuth($url)
            ->assertOk()
            ->assertSee('Confirm this address');

        $this->assertNull($user->fresh()->email_verified_at);

        $this->postAuth($url)
            ->assertOk()
            ->assertJsonPath('message', 'Email confirmed. Return to the sign-in window and continue.');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertGuest();

        $this->getAuth(route('verification.notice'))
            ->assertOk()
            ->assertSee('This email is confirmed');

        $this->postAuth(route('verification.continue'))
            ->assertOk()
            ->assertJsonPath('redirect', route('otp.show'));

        Mail::assertSent(LoginOtp::class);
    }

    public function test_a_tampered_verification_link_renders_the_auth_shell(): void
    {
        $user = User::factory()->unverified()->create();
        $this->startUnverified($user);

        $this->get($this->confirmationUrl().'x')
            ->assertForbidden()
            ->assertSee('This link is invalid or has expired.')
            ->assertSee(route('login'), false);
    }

    public function test_a_second_verification_resend_inside_the_minute_does_not_send_another_mail(): void
    {
        $user = User::factory()->unverified()->create();
        $this->startUnverified($user);

        $this->postAuth(route('verification.resend'))->assertOk();
        Mail::assertSent(ConfirmEmail::class, 2);

        $this->postAuth(route('verification.resend'))->assertStatus(429);
        Mail::assertSent(ConfirmEmail::class, 2);
    }

    public function test_a_guest_opening_the_desk_is_redirected_to_login(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    }

    public function test_a_signed_in_unverified_user_opening_the_desk_is_logged_out(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_an_authenticated_user_is_sent_to_the_desk_from_guest_and_pending_screens(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->get(route('login'))->assertRedirect(route('admin.dashboard'));
        $this->get(route('password.request'))->assertRedirect(route('admin.dashboard'));
        $this->get(route('password.reset', ['token' => 'token', 'email' => $user->email]))
            ->assertRedirect(route('admin.dashboard'));
        $this->get(route('verification.notice'))->assertRedirect(route('admin.dashboard'));
    }

    public function test_a_reset_request_returns_a_message_and_no_redirect(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson(route('password.email'), [
            'email' => $user->email,
        ]);

        $response->assertOk()->assertJsonPath('message', 'If that account exists, we sent a reset link.');
        $this->assertArrayNotHasKey('redirect', $response->json());
        Notification::assertSentTo($user, ResetPassword::class);

        $missing = $this->postJson(route('password.email'), [
            'email' => 'missing@example.com',
        ]);

        $missing->assertJsonPath('message', $response->json('message'));
        $this->assertArrayNotHasKey('redirect', $missing->json());
    }

    public function test_an_expired_reset_token_renders_the_auth_shell(): void
    {
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);

        $this->travel(61)->minutes();

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertForbidden()
            ->assertSee('This link is invalid or has expired.')
            ->assertSee(route('login'), false);
    }

    public function test_the_reset_form_changes_the_password_and_leaves_the_user_a_guest(): void
    {
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);

        $this->postJson(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk()->assertJsonPath('redirect', route('login'));

        $this->assertGuest();
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_remember_me_is_rejected_when_it_is_not_a_boolean(): void
    {
        $this->postJson(route('login.store'), [
            'email' => 'person@example.com',
            'password' => 'password',
            'remember' => 'maybe',
        ])->assertUnprocessable()->assertJsonValidationErrors(['remember']);
    }

    public function test_remember_me_sets_a_cookie_only_after_the_code_matches(): void
    {
        $user = User::factory()->create();

        $login = $this->postAuth(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => '1',
        ]);

        $login->assertOk()->assertCookieMissing($this->recallerName());

        $this->postAuth(route('otp.store'), ['code' => $this->sentCode()])
            ->assertOk()
            ->assertCookie($this->recallerName());
    }

    public function test_signing_in_without_remember_me_does_not_set_a_cookie(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user);

        $this->postAuth(route('otp.store'), ['code' => $code])
            ->assertOk()
            ->assertCookieMissing($this->recallerName());
    }

    public function test_a_remembered_sign_in_opens_the_desk_after_the_session_ends(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user, remember: true);

        $signedIn = $this->postAuth(route('otp.store'), ['code' => $code])->assertOk();
        $recaller = $this->recallerValue($signedIn);

        $this->forgetBrowser();

        $this->withUnencryptedCookie($this->recallerName(), $recaller)
            ->get(route('admin.dashboard'))
            ->assertOk();
    }

    public function test_logout_expires_the_remember_cookie(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user, remember: true);
        $signedIn = $this->postAuth(route('otp.store'), ['code' => $code]);
        $recaller = $this->recallerValue($signedIn);

        $this->withUnencryptedCookie($this->recallerName(), $recaller)
            ->post(route('logout'))
            ->assertRedirect(route('login'))
            ->assertCookieExpired($this->recallerName());

        $this->forgetBrowser();

        $this->withUnencryptedCookie($this->recallerName(), $recaller)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_a_password_reset_rejects_an_old_remember_cookie(): void
    {
        $user = User::factory()->create();
        $code = $this->codeAfterLogin($user, remember: true);
        $signedIn = $this->postAuth(route('otp.store'), ['code' => $code]);
        $recaller = $this->recallerValue($signedIn);
        $token = Password::broker()->createToken($user);

        $this->forgetBrowser();

        $this->postJson(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->forgetBrowser();

        $this->withUnencryptedCookie($this->recallerName(), $recaller)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_logout_invalidates_the_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    }

    private function codeAfterLogin(User $user, bool $remember = false): string
    {
        $payload = [
            'email' => $user->email,
            'password' => 'password',
        ];

        if ($remember) {
            $payload['remember'] = '1';
        }

        $this->postAuth(route('login.store'), $payload)
            ->assertOk()
            ->assertJsonPath('redirect', route('otp.show'));

        $code = null;

        Mail::assertSent(LoginOtp::class, function (LoginOtp $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        if (! is_string($code)) {
            $this->fail('The sign-in code was not sent.');
        }

        return $code;
    }

    private function startUnverified(User $user): void
    {
        $this->postAuth(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('redirect', route('verification.notice'));
    }

    private function confirmationUrl(): string
    {
        $url = null;

        Mail::assertSent(ConfirmEmail::class, function (ConfirmEmail $mail) use (&$url): bool {
            $url = $mail->verificationUrl();

            return true;
        });

        return $url ?? '';
    }

    private function wrongCode(string $code): string
    {
        return $code === '111111' ? '222222' : '111111';
    }

    private function postAuth(string $uri, array $data = []): TestResponse
    {
        return $this->carrySession($this->postJson($uri, $data));
    }

    private function getAuth(string $uri): TestResponse
    {
        return $this->carrySession($this->get($uri));
    }

    private function carrySession(TestResponse $response): TestResponse
    {
        $name = config('session.cookie');

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                $this->withUnencryptedCookie($name, $cookie->getValue());
            }
        }

        return $response;
    }

    private function recallerName(): string
    {
        return Auth::guard()->getRecallerName();
    }

    private function sentCode(): string
    {
        $code = null;

        Mail::assertSent(LoginOtp::class, function (LoginOtp $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        if (! is_string($code)) {
            $this->fail('The sign-in code was not sent.');
        }

        return $code;
    }

    private function recallerValue(TestResponse $response): string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $this->recallerName()) {
                return $cookie->getValue();
            }
        }

        $this->fail('The remember cookie was not set.');

        return '';
    }

    private function forgetBrowser(): void
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushSession();
        Auth::forgetGuards();
    }
}
