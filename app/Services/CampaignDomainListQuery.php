<?php

namespace App\Services;

use App\Models\CampaignDomain;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared scoped + filter query for domain directory listing and recheck-all.
 */
class CampaignDomainListQuery
{
    /**
     * @param  array{q?: string, connection?: string, category_id?: int|null, group_id?: int|null}  $filters
     * @return Builder<CampaignDomain>
     */
    public function matching(User $user, array $filters): Builder
    {
        $query = CampaignDomain::query();

        if (! $this->managesEveryDomain($user)) {
            $query->where('campaign_domains.user_id', $user->id);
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
     * @param  Builder<CampaignDomain>  $query
     */
    private function applyDomainSearch(Builder $query, string $search, User $user): void
    {
        if ($search === '') {
            return;
        }

        $like = '%'.$search.'%';

        $query->where(function (Builder $builder) use ($like, $search, $user): void {
            $builder->where('campaign_domains.name', 'ilike', $like)
                ->orWhere('campaign_domains.notes', 'ilike', $like)
                ->orWhereHas('category', function (Builder $categoryQuery) use ($like): void {
                    $categoryQuery->where('name', 'ilike', $like);
                })
                ->orWhereHas('group', function (Builder $groupQuery) use ($like): void {
                    $groupQuery->where('name', 'ilike', $like);
                });

            if (ctype_digit($search)) {
                $builder->orWhere('campaign_domains.last_error', (int) $search);
            }

            if ($this->managesEveryDomain($user)) {
                $builder->orWhereHas('user', function (Builder $ownerQuery) use ($like): void {
                    $ownerQuery->where('name', 'ilike', $like);
                });
            }
        });
    }

    /**
     * @param  Builder<CampaignDomain>  $query
     */
    private function applyCategoryGroupFilters(Builder $query, ?int $categoryId, ?int $groupId): void
    {
        if ($categoryId !== null) {
            $query->where('campaign_domains.campaign_category_id', $categoryId);
        }

        if ($groupId !== null) {
            $query->where('campaign_domains.campaign_group_id', $groupId);
        }
    }

    /**
     * @param  Builder<CampaignDomain>  $query
     */
    private function applyConnectionFilter(Builder $query, string $connection): void
    {
        match ($connection) {
            'connected' => $query->where('campaign_domains.connection_status', CampaignDomain::CONNECTION_CONNECTED),
            'checking' => $query->where('campaign_domains.connection_status', CampaignDomain::CONNECTION_CHECKING),
            'attention' => $query->whereNotIn('campaign_domains.connection_status', [
                CampaignDomain::CONNECTION_CONNECTED,
                CampaignDomain::CONNECTION_CHECKING,
            ]),
            'host_pressure' => $query->whereIn('campaign_domains.last_error', [503, 508]),
            default => null,
        };
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }
}
