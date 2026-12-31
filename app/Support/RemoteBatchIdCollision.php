<?php

namespace App\Support;

use App\Models\BatchDomain;
use App\Models\CampaignSite;
use Illuminate\Http\Client\Response;

class RemoteBatchIdCollision
{
    public const MESSAGE = 'This id is already used on this host by the other workspace.';

    public const REMOTE_MESSAGE = 'The remote site already has this batch id.';

    public function campaignHostBlocked(string $host, int $campaignId): bool
    {
        return $this->linkBatchHostHasId($host, $campaignId);
    }

    public function linkBatchHostBlocked(string $host, int $batchId): bool
    {
        return $this->campaignHostHasId($host, $batchId);
    }

    public function wpHostBlocked(string $host, int $wpBatchId): bool
    {
        return $this->linkBatchHostHasId($host, $wpBatchId)
            || $this->campaignHostHasId($host, $wpBatchId);
    }

    public function remoteReportsExistingId(Response $response): bool
    {
        if ($response->status() === 409) {
            return true;
        }

        $haystack = strtolower(trim(
            (string) $response->json('message')
            .' '
            .(string) $response->json('error')
            .' '
            .$response->body()
        ));

        if ($haystack === '') {
            return false;
        }

        $mentionsId = str_contains($haystack, 'batch_id') || str_contains($haystack, 'batch id');
        $mentionsExists = str_contains($haystack, 'already') || str_contains($haystack, 'exist');

        return $mentionsId && $mentionsExists;
    }

    private function linkBatchHostHasId(string $host, int $id): bool
    {
        return BatchDomain::query()
            ->where('batch_id', $id)
            ->whereHas('domain', function ($query) use ($host): void {
                $query->where('name', $host);
            })
            ->exists();
    }

    private function campaignHostHasId(string $host, int $id): bool
    {
        return CampaignSite::query()
            ->where('campaign_id', $id)
            ->whereHas('domain', function ($query) use ($host): void {
                $query->where('name', $host);
            })
            ->exists();
    }
}
