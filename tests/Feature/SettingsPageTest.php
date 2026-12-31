<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\SettingChange;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_view_settings(): void
    {
        $this->get(route('admin.settings.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_editor_cannot_view_or_update_settings(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->get(route('admin.settings.edit'))
            ->assertForbidden();

        $this->actingAs($editor)
            ->put(route('admin.settings.update'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_admin_can_view_settings_form(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('Settings')
            ->assertSee('Default chunk size')
            ->assertSee('Advanced distribution')
            ->assertSee('Webhook rotation (hours)')
            ->assertSee('at most 600 seconds so the queue cannot redeliver a still-running job');
    }

    public function test_admin_can_save_settings_and_overrides_config(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = $this->validPayload([
            'default_chunksize' => 250,
            'max_concurrent_per_group' => 7,
            'run_budget_seconds' => 80,
            'job_timeout_seconds' => 120,
            'group_slot_ttl_seconds' => 100,
            'soft_transient_backoff' => '30, 60, 120',
            'host_pressure_backoff' => '100, 200, 400',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $payload)
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseHas('settings', [
            'key' => 'default_chunksize',
            'value' => '250',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'max_concurrent_per_group',
            'value' => '7',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'soft_transient_backoff',
            'value' => '30, 60, 120',
        ]);

        $this->assertTrue(
            SettingChange::query()
                ->where('user_id', $admin->id)
                ->where('key', 'default_chunksize')
                ->where('new_value', '250')
                ->exists(),
        );

        $this->assertSame(250, (int) config('ldms.default_chunksize'));
        $this->assertSame(7, (int) config('batch_distribution.max_concurrent_per_group'));
        $this->assertSame([30, 60, 120], config('batch_distribution.soft_transient_backoff'));
        $this->assertSame([100, 200, 400], config('batch_distribution.host_pressure_backoff'));

        Cache::forget(AppSettings::CACHE_KEY);
        AppSettings::applyOverrides();

        $this->assertSame(250, (int) config('ldms.default_chunksize'));
        $this->assertSame([30, 60, 120], config('batch_distribution.soft_transient_backoff'));
    }

    public function test_rejects_invalid_chunksize_and_backoff(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'default_chunksize' => 0,
                'soft_transient_backoff' => '60, abc, 300',
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHasErrors(['default_chunksize', 'soft_transient_backoff']);

        $this->assertSame(0, Setting::query()->count());
    }

    public function test_rejects_inconsistent_timing_rules(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'run_budget_seconds' => 90,
                'job_timeout_seconds' => 80,
                'group_slot_ttl_seconds' => 95,
                'http_connect_timeout_seconds' => 10,
                'http_timeout_seconds' => 5,
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHasErrors([
                'job_timeout_seconds',
                'group_slot_ttl_seconds',
                'http_timeout_seconds',
            ]);
    }

    public function test_batches_index_uses_default_chunksize_from_settings(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        Setting::query()->create([
            'key' => 'default_chunksize',
            'value' => '175',
        ]);
        Cache::forget(AppSettings::CACHE_KEY);
        AppSettings::applyOverrides();

        $this->actingAs($admin)
            ->get(route('admin.batches.index'))
            ->assertOk()
            ->assertSee('data-default-chunksize="175"', false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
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
            'webhook_rotate_hours' => 24,
        ], $overrides);
    }
}
