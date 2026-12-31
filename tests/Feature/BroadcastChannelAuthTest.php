<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BroadcastChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Null/log broadcasters skip channel ACL. Use Reverb (Pusher protocol) for real auth checks.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-id',
            'broadcasting.connections.reverb.options' => [
                'host' => 'localhost',
                'port' => 8080,
                'scheme' => 'http',
                'useTLS' => false,
            ],
        ]);

        // Channels were registered on the boot-time default connection; re-register on Reverb.
        require base_path('routes/channels.php');
    }

    public function test_user_can_join_own_domains_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$user->id.'.domains',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_user_cannot_join_another_users_domains_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$other->id.'.domains',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_join_admin_domains_channel(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.domains',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_editor_cannot_join_admin_domains_channel(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.domains',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_user_can_join_own_batches_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$user->id.'.batches',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_user_cannot_join_another_users_batches_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$other->id.'.batches',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_join_admin_batches_channel(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.batches',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_editor_cannot_join_admin_batches_channel(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.batches',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }
}
