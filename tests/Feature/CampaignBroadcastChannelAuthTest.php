<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignBroadcastChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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

        require base_path('routes/channels.php');
    }

    public function test_user_can_join_own_campaign_domains_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$user->id.'.campaign-domains',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_user_cannot_join_another_users_campaign_domains_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$other->id.'.campaign-domains',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_join_admin_campaign_domains_channel(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.campaign-domains',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_editor_cannot_join_admin_campaign_domains_channel(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.campaign-domains',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_user_can_join_own_campaigns_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$user->id.'.campaigns',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_user_cannot_join_another_users_campaigns_channel(): void
    {
        $user = User::factory()->create(['role' => 'editor']);
        $other = User::factory()->create(['role' => 'editor']);

        $this->actingAs($user)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-user.'.$other->id.'.campaigns',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_join_admin_campaigns_channel(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.campaigns',
                'socket_id' => '1234.5678',
            ])
            ->assertOk();
    }

    public function test_editor_cannot_join_admin_campaigns_channel(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-admin.campaigns',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }
}
