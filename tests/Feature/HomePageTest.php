<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePageTest extends TestCase
{
    public function test_home_explains_the_desk_and_links_to_the_admin_dashboard(): void
    {
        $response = $this->get(route('home'));

        $response->assertOk();
        $response->assertSeeText('LINK DISTRIBUTION MANAGEMENT SYSTEM');
        $response->assertSeeText('Fifty links at a chunk of ten means five requests for each domain.');
        $response->assertSeeText('Add the domain');
        $response->assertSeeText('Organize your sites');
        $response->assertSeeText('Build the batch');
        $response->assertSeeText('Follow the delivery');
        $response->assertSee('href="'.route('admin.dashboard').'"', false);
        $response->assertSee(asset('enhanced-favicon.webp'), false);
        $response->assertSeeText('One workspace.');
        $response->assertSee('href="#how-it-works"', false);
        $response->assertSee('id="how-it-works"', false);
        $response->assertSee('href="#main-content"', false);
        $response->assertSee('name="workflow"', false);
    }

    public function test_home_has_a_labeled_example_planner_without_a_submission_action(): void
    {
        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertSee('x-data="homePlanner"', false)
            ->assertSee('for="planner-links"', false)
            ->assertSee('for="planner-domains"', false)
            ->assertSee('for="planner-chunk"', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSeeText('Interactive example only. No links are sent.')
            ->assertSeeText('Enable JavaScript to adjust this example.')
            ->assertDontSee('<form', false)
            ->assertDontSee('data-admin-theme', false);
    }
}
