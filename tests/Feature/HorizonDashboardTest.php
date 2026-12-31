<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HorizonDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/horizon')
            ->assertRedirect(route('login'));
    }

    public function test_unverified_user_is_redirected_to_login(): void
    {
        $this->actingAs(User::factory()->unverified()->create())
            ->get('/horizon')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedRoles(): array
    {
        return [
            'editor' => ['editor'],
            'moderator' => ['moderator'],
        ];
    }

    #[DataProvider('refusedRoles')]
    public function test_refuses_roles_that_cannot_manage_accounts(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user)
            ->get('/horizon')
            ->assertForbidden();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allowedRoles(): array
    {
        return [
            'admin' => ['admin'],
            'super_admin' => ['super_admin'],
        ];
    }

    #[DataProvider('allowedRoles')]
    public function test_allows_account_managers_to_open_the_dashboard(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user)
            ->get('/horizon')
            ->assertOk()
            ->assertSee('Horizon', false);
    }

    public function test_admin_can_open_the_failed_jobs_screen(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get('/horizon/failed')
            ->assertOk()
            ->assertSee('Horizon', false);
    }

    public function test_admin_dashboard_shows_the_horizon_link(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Horizon')
            ->assertSee(route('horizon.index'), false);
    }

    public function test_editor_dashboard_hides_the_horizon_link(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Horizon');
    }
}
