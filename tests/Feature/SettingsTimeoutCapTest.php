<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SettingsTimeoutCapTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejects_job_timeout_above_queue_retry_window(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'job_timeout_seconds' => 601,
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHasErrors([
                'job_timeout_seconds' => 'Job timeout cannot exceed 600 seconds.',
            ]);

        $this->assertSame(0, Setting::query()->count());
    }

    public function test_rejects_run_budget_above_queue_retry_window(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('admin.settings.edit'))
            ->put(route('admin.settings.update'), $this->validPayload([
                'run_budget_seconds' => 601,
                'job_timeout_seconds' => 600,
            ]))
            ->assertRedirect(route('admin.settings.edit'))
            ->assertSessionHasErrors([
                'run_budget_seconds' => 'Run budget cannot exceed 600 seconds.',
            ]);

        $this->assertSame(0, Setting::query()->count());
    }

    public function test_saved_timeout_above_cap_is_clamped_when_applied(): void
    {
        Setting::query()->create([
            'key' => 'job_timeout_seconds',
            'value' => '3600',
        ]);
        Setting::query()->create([
            'key' => 'run_budget_seconds',
            'value' => '900',
        ]);
        Cache::forget(AppSettings::CACHE_KEY);

        AppSettings::applyOverrides();

        $this->assertSame(600, (int) config('batch_distribution.job_timeout_seconds'));
        $this->assertSame(600, (int) config('batch_distribution.run_budget_seconds'));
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
