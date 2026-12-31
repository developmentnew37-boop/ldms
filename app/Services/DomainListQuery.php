<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared scoped + filter query for domain directory listing and recheck-all.
 */
class DomainListQuery
{
    /**
     * @param  array{q?: string, connection?: string, category_id?: int|null, group_id?: int|null}  $filters
     * @return Builder<Domain>
     */
    public function matching(User $user, array $filters): Builder
    {
        $query = Domain::query();

        if (! $this->managesEveryDomain($user)) {
            $query->where('domains.user_id', $user->id);
        }

        $categoryId = $filters['category_id'] ?? null;
        $groupId = $filters['group_id'] ?? null;

        $this->applyDomainSearch($query, trim((string) ($filters['q'] ?? '')), $user);
        $this->applyCategoryGroupFilters(
            $query,
            is_int($categoryId) ? $categoryId : null,
            is_int($groupId) ? $groupId : null,
        );
        $this->applyConnectionFilter($query, (string) ($filters['connection'] ?? 'all'));

        return $query;
    }

    /**
     * @param  Builder<Domain>  $query
     */
    private function applyDomainSearch(Builder $query, string $search, User $user): void
    {
        if ($search === '') {
            return;
        }

        $like = '%'.$search.'%';

        $query->where(function (Builder $builder) use ($like, $search, $user): void {
            $builder->where('domains.name', 'ilike', $like)
                ->orWhere('domains.notes', 'ilike', $like)
                ->orWhereHas('category', function (Builder $categoryQuery) use ($like): void {
                    $categoryQuery->where('name', 'ilike', $like);
                })
                ->orWhereHas('group', function (Builder $groupQuery) use ($like): void {
                    $groupQuery->where('name', 'ilike', $like);
                });

            if (ctype_digit($search)) {
                $builder->orWhere('domains.last_error', (int) $search);
            }

            if ($this->managesEveryDomain($user)) {
                $builder->orWhereHas('user', function (Builder $ownerQuery) use ($like): void {
                    $ownerQuery->where('name', 'ilike', $like);
                });
            }
        });
    }

    /**
     * @param  Builder<Domain>  $query
     */
    private function applyCategoryGroupFilters(Builder $query, ?int $categoryId, ?int $groupId): void
    {
        if ($categoryId !== null) {
            $query->where('domains.category_id', $categoryId);
        }

        if ($groupId !== null) {
            $query->where('domains.group_id', $groupId);
        }
    }

    /**
     * @param  Builder<Domain>  $query
     */
    private function applyConnectionFilter(Builder $query, string $connection): void
    {
        match ($connection) {
            'connected' => $query->where('domains.connection_status', Domain::CONNECTION_CONNECTED),
            'checking' => $query->where('domains.connection_status', Domain::CONNECTION_CHECKING),
            'attention' => $query->whereNotIn('domains.connection_status', [
                Domain::CONNECTION_CONNECTED,
                Domain::CONNECTION_CHECKING,
            ]),
            'host_pressure' => $query->whereIn('domains.last_error', [503, 508]),
            default => null,
        };
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }
}
