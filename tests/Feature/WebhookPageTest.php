<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WebhookPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.webhook.show'))
            ->assertRedirect(route('login'));
    }

    public function test_confirmed_user_can_view_their_webhook_page(): void
    {
        $user = User::factory()->create(['role' => 'editor']);
        $secret = (string) $user->webhook()->firstOrFail()->secret;

        $this->actingAs($user)
            ->get(route('admin.webhook.show'))
            ->assertOk()
            ->assertSee('Webhook')
            ->assertSee('/webhooks/domains')
            ->assertSee('/webhooks/secret')
            ->assertSee('Reveal')
            ->assertSee('Rotate now')
            ->assertSee('domain_type')
            ->assertSee('••••••••••••••••••••••••••••••••', false);
    }

    public function test_user_can_rotate_their_webhook_secret(): void
    {
        $user = User::factory()->create();
        $webhook = $user->webhook()->firstOrFail();
        $previous = $webhook->secret;

        $this->actingAs($user)
            ->from(route('admin.webhook.show'))
            ->post(route('admin.webhook.rotate'))
            ->assertRedirect(route('admin.webhook.show'))
            ->assertSessionHas('toast.type', 'success');

        $webhook->refresh();
        $this->assertNotSame($previous, $webhook->secret);
        $this->assertSame($previous, $webhook->previous_secret);
        $this->assertTrue($webhook->previous_valid_until?->greaterThan(now()->addMinutes(50)));
    }

    public function test_creating_an_account_creates_a_webhook_secret(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('admin.accounts.store'), [
                'name' => 'Webhook Owner',
                'email' => 'webhook-owner@example.com',
                'role' => 'editor',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertRedirect(route('admin.accounts.index'));

        $created = User::query()->where('email', 'webhook-owner@example.com')->firstOrFail();
        $this->assertTrue(UserWebhook::query()->where('user_id', $created->id)->exists());
    }

    public function test_admin_can_save_webhook_rotation_hours(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), [
                'default_chunksize' => 100,
                'max_concurrent_per_group' => 5,
                'run_budget_seconds' => 90,
                'job_timeout_seconds' => 120,
                'http_connect_timeout_seconds' => 3,
                'http_timeout_seconds' => 15,
                'max_send_attempts' => 5,
                'queue_tries' => 100,
                'continue_release_seconds' => 2,
                'group_slot_ttl_seconds' => 150,
                'soft_transient_backoff' => '60, 120, 300, 600',
                'host_pressure_backoff' => '300, 600, 1200, 1800',
                'auto_retry_enabled' => 1,
                'auto_retry_at' => '00:00',
                'auto_retry_batch_limit' => 10,
                'auto_retry_max_pending_jobs' => 25,
                'auto_retry_max_pending_deletion_jobs' => 25,
                'webhook_rotate_hours' => 6,
            ])
            ->assertRedirect(route('admin.settings.edit'));

        $this->assertDatabaseHas('settings', [
            'key' => 'webhook_rotate_hours',
            'value' => '6',
        ]);
        $this->assertSame(6, (int) config('ldms.webhook_rotate_hours'));
    }
}
