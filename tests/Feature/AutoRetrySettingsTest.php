<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AutoRetrySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_settings_form_shows_auto_retry_fields_and_timezone(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.settings.edit'))
            ->assertOk()
            ->assertSee('Scheduled auto-retry')
            ->assertSee('settings-switch', false)
            ->assertSee('role="switch"', false)
            ->assertSee('Auto-retry time')
            ->assertSee('Uses the application timezone ('.config('app.timezone').')', false)
            ->assertSee('Auto-retry batch cap')
            ->assertSee('Distribution queue limit')
            ->assertSee('Deletion queue limit');
    }

    public function test_admin_can_save_auto_retry_settings_including_midnight(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'auto_retry_at' => '01:30',
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHas('toast.message', 'Settings saved.');

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'auto_retry_enabled' => 0,
                'auto_retry_at' => '00:00',
                'auto_retry_batch_limit' => 12,
                'auto_retry_max_pending_jobs' => 8,
                'auto_retry_max_pending_deletion_jobs' => 6,
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHas('toast.message', 'Settings saved.');

        $this->assertDatabaseHas('settings', [
            'key' => 'auto_retry_enabled',
            'value' => '0',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'auto_retry_at',
            'value' => '00:00',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'auto_retry_batch_limit',
            'value' => '12',
        ]);

        Cache::forget(AppSettings::CACHE_KEY);
        AppSettings::applyOverrides();

        $this->assertFalse(AppSettings::autoRetryEnabled());
        $this->assertSame('00:00', AppSettings::autoRetryAt());
        $this->assertSame(12, AppSettings::autoRetryBatchLimit());
        $this->assertSame(8, AppSettings::autoRetryMaxPendingJobs());
        $this->assertSame(6, AppSettings::autoRetryMaxPendingDeletionJobs());
        $this->assertSame('00:00', AppSettings::formValues()['auto_retry_at']);
        $this->assertSame(0, AppSettings::formValues()['auto_retry_enabled']);
    }

    public function test_rejects_invalid_auto_retry_time_and_batch_cap(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'auto_retry_at' => '24:00',
                'auto_retry_batch_limit' => 51,
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHasErrors(['auto_retry_at', 'auto_retry_batch_limit']);

        $this->assertSame(0, Setting::query()->whereIn('key', AppSettings::autoRetryKeys())->count());
    }

    public function test_distribution_setting_save_still_restarts_queue_workers(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'default_chunksize' => 175,
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHas('toast.message', 'Settings saved. Queue workers will restart to pick up the new values.');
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
