<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_renders_the_shell(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('admin.dashboard'));

        $response->assertOk();
        $response->assertSeeText('LDMS');
        $response->assertSeeText('DiamondLinks');
        $response->assertDontSeeText('Link queued');
        $response->assertDontSeeText('Distribution finished');
        $response->assertDontSeeText('Profile');
        $response->assertSeeText('Signed in as');
        $response->assertSee('aria-label="Breadcrumb"', false);
        $response->assertSee('aria-controls="account-panel"', false);
        $response->assertSee('action="'.route('logout').'"', false);
        $response->assertSeeText('Sign out');
        $response->assertSeeText('Categories');
        $response->assertSeeText('Link batches');
        $response->assertSeeText('Distribution workspace');
        $response->assertSeeText('Campaigns');
        $response->assertSee(route('admin.campaigns.index'), false);
        $response->assertSeeText('Collapse sidebar');
        $response->assertSee('aria-label="Close navigation"', false);
        $response->assertSee('aria-controls="sidebar-distribution"', false);
        $response->assertSee('aria-controls="sidebar-campaigns"', false);
        $response->assertDontSee('aria-controls="sidebar-organization"', false);
        $response->assertSeeText('Total deliveries');
        $response->assertSeeText('Successful deliveries');
        $response->assertSeeText('Failed deliveries');
        $response->assertSeeText('Success rate');
        $response->assertSeeText('Delivery performance');
        $response->assertSeeText('Delivery outcomes');
        $response->assertSeeText('Recent batches');
        $response->assertSeeText('Recent activity');
        $response->assertDontSeeText('Demo data');
        $response->assertDontSeeText('All figures are illustrative; no distributions are being sent.');
        $response->assertSeeText('No batches in the last 180 days');
        $response->assertSeeText('Batches created in this period.');
        $response->assertSee('data-batches=', false);
        $response->assertSee('data-end-date=', false);
        $response->assertSee('data-batches-url="'.route('admin.dashboard.batches').'"', false);
        $response->assertSee('data-dashboard-chart="trend"', false);
        $response->assertSee('data-dashboard-chart="outcomes"', false);
        $response->assertSeeText('Last 7 days');
        $response->assertSeeText('Last 30 days');
        $response->assertSeeText('Last 90 days');
        $response->assertDontSeeText('Admin / Dashboard');
        $response->assertDontSeeText('Sample data. These figures are not live.');
        $response->assertDontSeeText('Cameron');
        $response->assertDontSeeText('School Management');
        $response->assertSee('href="'.route('admin.dashboard').'"', false);
        $response->assertDontSee('href="#"', false);
        $response->assertSee('ldms-sidebar', false);
        $response->assertSee(asset('favicon.ico'), false);
        $response->assertDontSee('M3.75 6C3.75 4.75736', false);
    }

    public function test_dashboard_embeds_live_batch_payload(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'name' => 'November live batch',
            'total_links' => 10,
            'total_domains' => 2,
            'processed_count' => 20,
            'success_count' => 18,
            'failed_count' => 2,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('November live batch', false)
            ->assertSee('"id":"'.$batch->id.'"', false)
            ->assertSee('"successful":18', false)
            ->assertSee('"failed":2', false);
    }

    public function test_dashboard_batches_json_scopes_and_excludes_old_batches(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $editor = User::factory()->create(['role' => 'editor']);
        $own = Batch::factory()->for($editor)->create(['name' => 'Editor own batch']);
        $other = Batch::factory()->for($admin)->create(['name' => 'Admin owned batch']);
        $old = Batch::factory()->for($editor)->create([
            'name' => 'Ancient batch',
            'created_at' => now()->subDays(200),
            'updated_at' => now()->subDays(200),
        ]);

        $editorPayload = $this->actingAs($editor)
            ->getJson(route('admin.dashboard.batches'))
            ->assertOk()
            ->json();

        $editorIds = collect($editorPayload['batches'])->pluck('id')->all();
        $this->assertContains((string) $own->id, $editorIds);
        $this->assertNotContains((string) $other->id, $editorIds);
        $this->assertNotContains((string) $old->id, $editorIds);
        $this->assertArrayHasKey('endDate', $editorPayload);

        $adminPayload = $this->actingAs($admin)
            ->getJson(route('admin.dashboard.batches'))
            ->assertOk()
            ->json('batches');

        $adminIds = collect($adminPayload)->pluck('id')->all();
        $this->assertContains((string) $own->id, $adminIds);
        $this->assertContains((string) $other->id, $adminIds);
        $this->assertNotContains((string) $old->id, $adminIds);

        $ownedByEditor = collect($adminPayload)->firstWhere('id', (string) $own->id);
        $this->assertSame($editor->name, $ownedByEditor['subtitle']);
    }

    public function test_navbar_shows_the_signed_in_identity_as_escaped_text(): void
    {
        $user = User::factory()->make(['name' => '<script>alert(1)</script>']);
        $this->actingAs($user);

        $view = $this->view('components.dashboard.navbar', ['title' => '<img src=x onerror=alert(1)>']);

        $view->assertSee($user->name)
            ->assertSee($user->email)
            ->assertSee('<img src=x onerror=alert(1)>')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertDontSee('type="search"', false)
            ->assertSeeText('Sign out');
    }

    public function test_admin_theme_control_renders_accessible_choices_and_early_restoration(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('admin.dashboard'));

        $response->assertOk()
            ->assertSee('data-admin-theme', false)
            ->assertSeeInOrder(['ldms-theme', '</head>', 'id="theme-trigger"'], false)
            ->assertSee('aria-label="Theme: System"', false)
            ->assertSee('x-bind:aria-label="$store.theme.label"', false)
            ->assertSee('aria-controls="theme-panel"', false)
            ->assertSee('aria-labelledby="theme-trigger"', false)
            ->assertSee('name="workspace-theme"', false)
            ->assertSee('value="light"', false)
            ->assertSee('value="dark"', false)
            ->assertSee('value="system"', false)
            ->assertSeeText('Appearance');
    }

    public function test_public_layout_does_not_initialize_the_admin_theme(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertDontSee('data-admin-theme', false)
            ->assertDontSee('ldms-theme', false)
            ->assertDontSee('name="workspace-theme"', false);
    }

    public function test_sidebar_stylesheet_keeps_floating_redesign_tokens(): void
    {
        $css = file_get_contents(resource_path('css/sidebar.css'));

        $this->assertIsString($css);
        $this->assertStringContainsString('--sidebar-gutter: .75rem', $css);
        $this->assertStringContainsString('--sidebar-width: 16.25rem', $css);
        $this->assertStringContainsString('border-radius: 1.5rem', $css);
        $this->assertStringContainsString('background: #c63e14', $css);
        $this->assertStringContainsString('width: 2.75rem', $css);
        $this->assertStringContainsString('height: 2.75rem', $css);
        $this->assertStringContainsString('.sidebar-footer', $css);
        $this->assertStringContainsString('background: var(--admin-raised, #f5f5f7)', $css);
        $this->assertStringNotContainsString('.sidebar-brand-mark {
        width: 2.25rem', $css);
    }

    public function test_dashboard_redirects_guests_to_login(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    }

    public function test_dashboard_rejects_an_unverified_user(): void
    {
        $this->actingAs(User::factory()->unverified()->create(['remember_token' => null]))
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_batch_page_keeps_its_workspace_without_dashboard_charts(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('admin.batches.index'))
            ->assertOk()
            ->assertSeeText('Links Batch')
            ->assertSeeText('No batches yet')
            ->assertDontSee('data-dashboard-chart', false)
            ->assertDontSeeText('Demo data');
    }
}
