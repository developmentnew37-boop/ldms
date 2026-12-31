<?php

namespace App\Support;

use App\Models\CampaignDomain;
use App\Models\Domain;
use App\Models\WpDomain;

final class ReservedHost
{
    public static function usedByLinkBatchesOrCampaigns(string $host): bool
    {
        return Domain::query()->where('name', $host)->exists()
            || CampaignDomain::query()->where('name', $host)->exists();
    }

    public static function usedByWp(string $host): bool
    {
        return WpDomain::query()->where('name', $host)->exists();
    }

    public static function otherWorkspaceMessage(): string
    {
        return 'This domain is already used in another workspace.';
    }
}
