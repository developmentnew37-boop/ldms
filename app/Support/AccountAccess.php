<?php

namespace App\Support;

use App\Models\AccountChange;
use App\Models\User;

class AccountAccess
{
    /**
     * @return list<string>
     */
    public static function roles(): array
    {
        return ['super_admin', 'admin', 'moderator', 'editor'];
    }

    public static function managesAccounts(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }

    public static function isSuperAdmin(User $user): bool
    {
        return $user->role === 'super_admin';
    }

    /**
     * Roles the actor may assign when creating or updating another user.
     *
     * @return list<string>
     */
    public static function assignableRoles(User $actor): array
    {
        if (self::isSuperAdmin($actor)) {
            return self::roles();
        }

        return ['admin', 'moderator', 'editor'];
    }

    public static function canAssignRole(User $actor, string $role): bool
    {
        return in_array($role, self::assignableRoles($actor), true);
    }

    public static function canDelete(User $actor, User $target): bool
    {
        if (! self::managesAccounts($actor)) {
            return false;
        }

        if ((int) $actor->id === (int) $target->id) {
            return false;
        }

        if (self::isSuperAdmin($target)) {
            return false;
        }

        return ! self::hasOwnedResources($target);
    }

    public static function canChangeRole(User $actor, User $target, string $newRole): bool
    {
        if (! self::managesAccounts($actor)) {
            return false;
        }

        if ((int) $actor->id === (int) $target->id) {
            return false;
        }

        if (! self::canAssignRole($actor, $newRole)) {
            return false;
        }

        if (self::isSuperAdmin($target) && $newRole !== 'super_admin' && self::superAdminCount() <= 1) {
            return false;
        }

        return true;
    }

    public static function canDeactivate(User $actor, User $target): bool
    {
        if (! self::managesAccounts($actor)) {
            return false;
        }

        if ((int) $actor->id === (int) $target->id) {
            return false;
        }

        if (self::isSuperAdmin($target) && self::superAdminCount() <= 1) {
            return false;
        }

        return $target->disabled_at === null;
    }

    public static function canReactivate(User $actor, User $target): bool
    {
        return self::managesAccounts($actor) && $target->disabled_at !== null;
    }

    public static function hasOwnedResources(User $user): bool
    {
        return $user->domains()->exists()
            || $user->batches()->exists()
            || $user->categories()->exists()
            || $user->groups()->exists()
            || $user->imports()->exists();
    }

    public static function superAdminCount(): int
    {
        return User::query()->where('role', 'super_admin')->count();
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function audit(?User $actor, User $target, string $action, array $meta = []): void
    {
        AccountChange::query()->create([
            'actor_id' => $actor?->id,
            'user_id' => $target->id,
            'action' => $action,
            'meta' => $meta === [] ? null : $meta,
            'created_at' => now(),
        ]);
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            'super_admin' => 'Super admin',
            'admin' => 'Admin',
            'moderator' => 'Moderator',
            'editor' => 'Editor',
            default => $role,
        };
    }
}
