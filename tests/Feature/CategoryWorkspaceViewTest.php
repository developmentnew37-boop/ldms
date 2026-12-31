<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class CategoryWorkspaceViewTest extends TestCase
{
    public function test_category_workspace_renders_separate_columns_and_accessible_dialogs(): void
    {
        $this->actingAs(User::factory()->make());

        $view = $this->view('admin.categories', ['categories' => []]);

        $view->assertSeeText('Category directory')
            ->assertSeeText('Name')
            ->assertSeeText('Slug')
            ->assertSeeText('Owner')
            ->assertSeeText('Description')
            ->assertSee('aria-label="Search categories"', false)
            ->assertSee('aria-label="Category type"', false)
            ->assertSee('aria-labelledby="category-drawer-heading"', false)
            ->assertSee('aria-labelledby="category-delete-heading"', false)
            ->assertSee('action="'.route('admin.categories.store').'"', false)
            ->assertSeeText('Discard changes?')
            ->assertSeeText('Protected category')
            ->assertSeeText('Rows per page')
            ->assertDontSee('window.confirm', false);
    }

    public function test_category_workspace_keeps_untrusted_records_in_escaped_data(): void
    {
        $this->actingAs(User::factory()->make());

        $view = $this->view('admin.categories', ['categories' => [[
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
            ->assertSee('data-categories=', false);
    }
}
