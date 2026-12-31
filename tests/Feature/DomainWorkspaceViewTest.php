<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class DomainWorkspaceViewTest extends TestCase
{
    public function test_domain_workspace_renders_the_directory_and_dialogs(): void
    {
        $user = User::factory()->make();
        $this->actingAs($user);

        $view = $this->view('admin.domains', [
            'domains' => [],
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => 50,
                'total' => 0,
                'from' => null,
                'to' => null,
                'unfiltered_total' => 0,
            ],
            'summary' => [
                'connected' => 0,
                'checking' => 0,
                'attention' => 0,
                'hostPressure' => 0,
            ],
            'pendingIds' => [],
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => false,
            'imports' => [],
            'categories' => [['id' => 1, 'name' => 'Default', 'is_default' => true]],
            'groups' => [['id' => 1, 'name' => 'Default', 'is_default' => true]],
        ]);

        $view->assertSeeText('Domain directory')
            ->assertSeeText('Imports')
            ->assertSeeText('Import domains')
            ->assertSeeText('Name')
            ->assertSeeText('Category')
            ->assertSeeText('Group')
            ->assertSeeText('Owner')
            ->assertSeeText('Connection')
            ->assertSeeText('Last error')
            ->assertSeeText('Attempts')
            ->assertSeeText('Next attempt')
            ->assertSee('Retry connection for ', false)
            ->assertDontSee('x-show="clock && canRetry(domain)"', false)
            ->assertDontSee('>Notes</th>', false)
            ->assertSeeText('Notes')
            ->assertSee('aria-label="Search domains"', false)
            ->assertSee('aria-label="Category"', false)
            ->assertSee('aria-label="Group"', false)
            ->assertSeeText('All categories')
            ->assertSeeText('All groups')
            ->assertSee('aria-label="Connection"', false)
            ->assertSee('aria-labelledby="domain-drawer-heading"', false)
            ->assertSee('aria-labelledby="domain-delete-heading"', false)
            ->assertSee('aria-labelledby="domain-import-heading"', false)
            ->assertSee('aria-labelledby="domain-transfer-heading"', false)
            ->assertSeeText('Transfer domains')
            ->assertSeeText('Choose a category…')
            ->assertSeeText('Choose a group…')
            ->assertSee('role="tablist"', false)
            ->assertSeeText('Select page')
            ->assertSeeText('Deselect all')
            ->assertSee('data-transfer=', false)
            ->assertSee('data-transfer-group=', false)
            ->assertSee('aria-labelledby="domain-imports-heading"', false)
            ->assertSee('action="'.route('admin.domains.store').'"', false)
            ->assertSee('data-imports=', false)
            ->assertSeeText('Discard changes?')
            ->assertSeeText('Rows per page')
            ->assertSeeText('Loading domains…')
            ->assertDontSee('window.confirm', false);
    }

    public function test_domain_workspace_keeps_untrusted_records_in_escaped_data(): void
    {
        $user = User::factory()->make();
        $this->actingAs($user);

        $view = $this->view('admin.domains', [
            'domains' => [[
                'id' => 1,
                'name' => '<script>alert(1)</script>',
                'notes' => '\' onmouseover="alert(2)"',
                'category' => '<img src=x onerror=alert(3)>',
                'group' => 'News',
                'connection' => 'connected',
                'connection_label' => 'Connected',
            ]],
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => 50,
                'total' => 1,
                'from' => 1,
                'to' => 1,
                'unfiltered_total' => 1,
            ],
            'summary' => [
                'connected' => 1,
                'checking' => 0,
                'attention' => 0,
                'hostPressure' => 0,
            ],
            'pendingIds' => [],
            'authUserId' => (int) $user->id,
            'listensAsAdmin' => false,
            'imports' => [[
                'id' => 9,
                'filename' => '<script>alert(4)</script>',
                'status' => 'success',
                'total_rows' => 1,
                'rows_imported' => 1,
                'rows_skipped' => 0,
                'created_at' => '2026-11-09T00:00:00+00:00',
                'updated_at' => '2026-11-09T00:00:00+00:00',
            ]],
            'categories' => [],
            'groups' => [],
        ]);

        $view->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(3)>', false)
            ->assertDontSee('\' onmouseover="alert(2)"', false)
            ->assertDontSee('<script>alert(4)</script>', false)
            ->assertSee('data-domains=', false)
            ->assertSee('data-imports=', false);
    }
}
