<?php

namespace Tests\Feature;

use App\Models\AccountChange;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AccountsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_cannot_access_accounts(): void
    {
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($editor)
            ->get(route('admin.accounts.index'))
            ->assertForbidden();
    }

    public function test_admin_can_create_admin_but_not_super_admin(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.accounts.create'))
            ->assertOk()
            ->assertDontSee('value="super_admin"', false);

        $this->actingAs($admin)
            ->post(route('admin.accounts.store'), [
                'name' => 'New Admin',
                'email' => 'new-admin@example.com',
                'role' => 'admin',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertRedirect(route('admin.accounts.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'new-admin@example.com',
            'role' => 'admin',
        ]);

        $created = User::query()->where('email', 'new-admin@example.com')->first();
        $this->assertNull($created?->email_verified_at);

        $this->actingAs($admin)
            ->post(route('admin.accounts.store'), [
                'name' => 'Bad Super',
                'email' => 'bad-super@example.com',
                'role' => 'super_admin',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertSessionHasErrors('role');
    }

    public function test_super_admin_can_create_super_admin(): void
    {
        Mail::fake();

        $super = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($super)
            ->post(route('admin.accounts.store'), [
                'name' => 'Second Super',
                'email' => 'second-super@example.com',
                'role' => 'super_admin',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertRedirect(route('admin.accounts.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'second-super@example.com',
            'role' => 'super_admin',
        ]);
    }

    public function test_cannot_delete_super_admin_or_self(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        $otherSuper = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($super)
            ->from(route('admin.accounts.index'))
            ->delete(route('admin.accounts.destroy', $otherSuper))
            ->assertRedirect()
            ->assertSessionHasErrors('account');

        $this->assertDatabaseHas('users', ['id' => $otherSuper->id]);

        $this->actingAs($admin)
            ->from(route('admin.accounts.index'))
            ->delete(route('admin.accounts.destroy', $admin))
            ->assertRedirect()
            ->assertSessionHasErrors('account');
    }

    public function test_cannot_delete_user_with_owned_resources_but_can_deactivate(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        $editor = User::factory()->create(['role' => 'editor']);

        $editor->categories()->create([
            'name' => 'Owned',
            'slug' => 'owned-'.$editor->id,
        ]);

        $this->actingAs($super)
            ->from(route('admin.accounts.index'))
            ->delete(route('admin.accounts.destroy', $editor))
            ->assertRedirect()
            ->assertSessionHasErrors('account');

        $this->actingAs($super)
            ->post(route('admin.accounts.deactivate', $editor))
            ->assertRedirect(route('admin.accounts.index'));

        $this->assertNotNull($editor->fresh()?->disabled_at);

        $this->assertTrue(
            AccountChange::query()
                ->where('user_id', $editor->id)
                ->where('action', 'deactivated')
                ->exists(),
        );
    }

    public function test_disabled_user_cannot_sign_in(): void
    {
        $user = User::factory()->create([
            'role' => 'editor',
            'email' => 'disabled@example.com',
            'password' => 'password',
            'disabled_at' => now(),
        ]);

        $this->postJson(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This account has been deactivated. Contact an administrator.']);
    }

    public function test_cannot_demote_or_deactivate_last_super_admin(): void
    {
        $onlySuper = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($onlySuper)
            ->from(route('admin.accounts.index'))
            ->post(route('admin.accounts.deactivate', $onlySuper))
            ->assertRedirect()
            ->assertSessionHasErrors('account');

        $secondSuper = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($onlySuper)
            ->from(route('admin.accounts.edit', $secondSuper))
            ->patch(route('admin.accounts.update', $secondSuper), [
                'name' => $secondSuper->name,
                'role' => 'admin',
            ])
            ->assertRedirect(route('admin.accounts.index'));

        $this->assertSame('admin', $secondSuper->fresh()?->role);

        $this->actingAs($onlySuper)
            ->from(route('admin.accounts.edit', $admin))
            ->patch(route('admin.accounts.update', $admin), [
                'name' => $admin->name,
                'role' => 'editor',
            ])
            ->assertRedirect(route('admin.accounts.index'));

        $this->assertSame(1, User::query()->where('role', 'super_admin')->count());
    }

    public function test_can_delete_empty_editor_account(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        $editor = User::factory()->create(['role' => 'editor']);

        $this->actingAs($super)
            ->delete(route('admin.accounts.destroy', $editor))
            ->assertRedirect(route('admin.accounts.index'));

        $this->assertDatabaseMissing('users', ['id' => $editor->id]);
    }
}
