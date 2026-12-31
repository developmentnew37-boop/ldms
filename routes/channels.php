<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('user.{id}.domains', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('admin.domains', function (User $user): bool {
    return in_array($user->role, ['admin', 'super_admin'], true);
});

Broadcast::channel('user.{id}.batches', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('admin.batches', function (User $user): bool {
    return in_array($user->role, ['admin', 'super_admin'], true);
});

Broadcast::channel('user.{id}.campaign-domains', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('admin.campaign-domains', function (User $user): bool {
    return in_array($user->role, ['admin', 'super_admin'], true);
});

Broadcast::channel('user.{id}.campaigns', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('admin.campaigns', function (User $user): bool {
    return in_array($user->role, ['admin', 'super_admin'], true);
});

Broadcast::channel('user.{id}.wp-domains', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('admin.wp-domains', function (User $user): bool {
    return in_array($user->role, ['admin', 'super_admin'], true);
});

Broadcast::channel('user.{id}.wp-batches', function (User $user, int|string $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('admin.wp-batches', function (User $user): bool {
    return in_array($user->role, ['admin', 'super_admin'], true);
});
