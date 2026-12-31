<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class GroupWorkspaceViewTest extends TestCase
{
    public function test_group_workspace_renders_separate_columns_and_accessible_dialogs(): void
    {
        $this->actingAs(User::factory()->make());

        $view = $this->view('admin.groups', ['groups' => []]);

        $view->assertSeeText('Group directory')
            ->assertSeeText('Name')
            ->assertSeeText('Slug')
            ->assertSeeText('Owner')
            ->assertSeeText('Description')
            ->assertSee('aria-label="Search groups"', false)
            ->assertSee('aria-label="Group type"', false)
            ->assertSee('aria-labelledby="group-drawer-heading"', false)
            ->assertSee('aria-labelledby="group-delete-heading"', false)
            ->assertSee('action="'.route('admin.groups.store').'"', false)
            ->assertSeeText('Discard changes?')
            ->assertSeeText('Protected group')
            ->assertSeeText('Rows per page')
            ->assertDontSee('window.confirm', false);
    }

    public function test_group_workspace_keeps_untrusted_records_in_escaped_data(): void
    {
        $this->actingAs(User::factory()->make());

        $view = $this->view('admin.groups', ['groups' => [[
            'id' => 1,
            'name' => '<script>alert(1)</script>',
            'slug' => 'example',
            'description' => '\' onmouseover="alert(2)"',
            'owner' => '<img src=x onerror=alert(3)>',
            'is_default' => false,
        ]]]);

        $view->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(3)>', false)
            ->assertDontSee('\' onmouseover="alert(2)"', false)
            ->assertSee('data-groups=', false);
    }
}
