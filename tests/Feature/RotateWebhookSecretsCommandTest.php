<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UserWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RotateWebhookSecretsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_rotates_secrets_older_than_the_configured_interval(): void
    {
        config(['ldms.webhook_rotate_hours' => 24]);
        $user = User::factory()->create();
        $webhook = $user->webhook()->firstOrFail();
        $original = $webhook->secret;
        $webhook->forceFill(['rotated_at' => now()->subHours(25)])->save();

        $this->artisan('webhooks:rotate-secrets')
            ->expectsOutput('Rotated 1 webhook secret.')
            ->assertSuccessful();

        $webhook->refresh();
        $this->assertNotSame($original, $webhook->secret);
        $this->assertSame($original, $webhook->previous_secret);
        $this->assertTrue($webhook->previous_valid_until?->greaterThan(now()->addMinutes(50)));
    }

    public function test_does_not_rotate_a_fresh_secret(): void
    {
        config(['ldms.webhook_rotate_hours' => 24]);
        $user = User::factory()->create();
        $webhook = $user->webhook()->firstOrFail();
        $original = $webhook->secret;

        $this->artisan('webhooks:rotate-secrets')
            ->expectsOutput('Rotated 0 webhook secrets.')
            ->assertSuccessful();

        $this->assertSame($original, $webhook->refresh()->secret);
        $this->assertNull($webhook->previous_secret);
    }

    public function test_ensure_for_does_not_replace_an_existing_secret(): void
    {
        $user = User::factory()->create();
        $secret = $user->webhook()->firstOrFail()->secret;

        app(UserWebhookService::class)->ensureFor($user);

        $this->assertSame($secret, $user->webhook()->firstOrFail()->secret);
        $this->assertSame(1, $user->webhook()->count());
    }
}
