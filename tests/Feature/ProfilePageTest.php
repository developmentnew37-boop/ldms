<?php

namespace Tests\Feature;

use App\Models\AccountChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfilePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_profile(): void
    {
        $this->get(route('admin.profile.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_user_can_view_and_update_profile_name(): void
    {
        $user = User::factory()->create([
            'role' => 'editor',
            'name' => 'Old Name',
        ]);

        $this->actingAs($user)
            ->get(route('admin.profile.edit'))
            ->assertOk()
            ->assertSee('My profile')
            ->assertSee($user->email, false);

        $this->actingAs($user)
            ->from(route('admin.profile.edit'))
            ->put(route('admin.profile.update'), [
                'name' => 'New Name',
            ])
            ->assertRedirect(route('admin.profile.edit'))
            ->assertSessionHas('toast.type', 'success');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'New Name',
        ]);

        $this->assertTrue(
            AccountChange::query()
                ->where('user_id', $user->id)
                ->where('action', 'profile_updated')
                ->exists(),
        );
    }

    public function test_password_change_requires_current_password(): void
    {
        $user = User::factory()->create([
            'role' => 'editor',
            'password' => 'password',
        ]);

        $this->actingAs($user)
            ->from(route('admin.profile.edit'))
            ->put(route('admin.profile.update'), [
                'name' => $user->name,
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])
            ->assertRedirect(route('admin.profile.edit'))
            ->assertSessionHasErrors('current_password');
    }
}
