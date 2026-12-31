<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Support\CoalesceCampaignProgressUpdates;
use Illuminate\Support\Facades\DB;

class RecordCampaignSiteChunkResult
{
    public function __construct(private CampaignLinkAssignment $assignment) {}

    /**
     * @param  array<string, mixed>|null  $failureDetail
     */
    public function recordSuccess(
        CampaignSite $site,
        int $chunkId,
        int $successLinks,
        int $failedLinksInChunk,
        ?array $failureDetail = null,
    ): void {
        $campaignId = (int) $site->campaign_id;

        DB::transaction(function () use ($site, $chunkId, $successLinks, $failedLinksInChunk, $failureDetail): void {
            /** @var CampaignSite|null $row */
            $row = CampaignSite::query()->whereKey($site->id)->lockForUpdate()->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            if ($this->chunkAlreadyRecorded($row, $chunkId)) {
                return;
            }

            [$successLinks, $failedLinksInChunk] = $this->normalizedChunkCounts(
                $successLinks,
                $failedLinksInChunk,
                $this->linksInChunk($row, $chunkId),
            );

            if ($failedLinksInChunk > 0 && $failureDetail === null) {
                $failureDetail = [
                    'reason' => 'Remote reported partial failures in chunk.',
                ];
            }

            $chunkResults = $row->chunk_results ?? [];
            $chunkResults[(string) $chunkId] = [
                'success' => $successLinks,
                'failed' => $failedLinksInChunk,
            ];

            $failedData = $row->failed_links_chunks_data ?? [];

            if ($failureDetail !== null && $failedLinksInChunk > 0) {
                $failedData[(string) $chunkId] = $failureDetail;
            }

            $row->forceFill([
                'chunk_results' => $chunkResults,
                'failed_links_chunks_data' => $failedData === [] ? null : $failedData,
                'completed_chunks' => (int) $row->completed_chunks + 1,
                'completed_links' => (int) $row->completed_links + $successLinks,
                'failed_links' => (int) $row->failed_links + $failedLinksInChunk,
            ])->save();

            $this->rollUpCampaign($row->campaign_id, $successLinks, $failedLinksInChunk);
            $this->maybeCompleteSite($row);
            $this->maybeCompleteCampaign($row->campaign_id);
        });

        app(CoalesceCampaignProgressUpdates::class)->push($campaignId);
    }

    /**
     * @param  array<string, mixed>  $failureDetail
     */
    public function recordChunkFailure(
        CampaignSite $site,
        int $chunkId,
        int $linkCount,
        array $failureDetail,
    ): void {
        $campaignId = (int) $site->campaign_id;

        DB::transaction(function () use ($site, $chunkId, $linkCount, $failureDetail): void {
            /** @var CampaignSite|null $row */
            $row = CampaignSite::query()->whereKey($site->id)->lockForUpdate()->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            if ($this->chunkAlreadyRecorded($row, $chunkId)) {
                return;
            }

            $failedData = $row->failed_links_chunks_data ?? [];
            $failedData[(string) $chunkId] = $failureDetail;

            $row->forceFill([
                'failed_links_chunks_data' => $failedData,
                'failed_chunks' => (int) $row->failed_chunks + 1,
                'failed_links' => (int) $row->failed_links + $linkCount,
            ])->save();

            $this->rollUpCampaign($row->campaign_id, 0, $linkCount);
            $this->maybeCompleteSite($row);
            $this->maybeCompleteCampaign($row->campaign_id);
        });

        app(CoalesceCampaignProgressUpdates::class)->push($campaignId);
    }

    public function failRemainingChunks(CampaignSite $site, string $reason, ?int $httpStatus = null): void
    {
        $campaignId = (int) $site->campaign_id;

        DB::transaction(function () use ($site, $reason, $httpStatus): void {
            /** @var CampaignSite|null $row */
            $row = CampaignSite::query()->whereKey($site->id)->lockForUpdate()->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            $pending = $this->pendingChunkIds($row);
            $failedData = $row->failed_links_chunks_data ?? [];
            $failedChunks = 0;
            $failedLinks = 0;

            foreach ($pending as $chunkId) {
                $linkCount = $this->linksInChunk($row, $chunkId);
                $failedData[(string) $chunkId] = [
                    'reason' => $reason,
                    'http_status' => $httpStatus,
                ];
                $failedChunks++;
                $failedLinks += $linkCount;
            }

            if ($failedChunks === 0) {
                $attributes = [
                    'last_error' => $reason,
                    'next_attempt_at' => null,
                    'completed_at' => now(),
                ];

                if ((int) $row->failed_links === 0) {
                    $attributes['chunk_results'] = null;
                }

                $row->forceFill($attributes)->save();
                $this->maybeCompleteCampaign($row->campaign_id);

                return;
            }

            $row->forceFill([
                'failed_links_chunks_data' => $failedData,
                'failed_chunks' => (int) $row->failed_chunks + $failedChunks,
                'failed_links' => (int) $row->failed_links + $failedLinks,
                'last_error' => $reason,
                'next_attempt_at' => null,
                'completed_at' => now(),
            ])->save();

            $this->rollUpCampaign($row->campaign_id, 0, $failedLinks);
            $this->maybeCompleteCampaign($row->campaign_id);
        });

        app(CoalesceCampaignProgressUpdates::class)->push($campaignId);
    }

    /**
     * @return list<int>
     */
    public function pendingChunkIds(CampaignSite $site): array
    {
        $total = max(0, (int) $site->total_chunks);
        $pending = [];

        for ($chunkId = 1; $chunkId <= $total; $chunkId++) {
            if (! $this->chunkAlreadyRecorded($site, $chunkId)) {
                $pending[] = $chunkId;
            }
        }

        return $pending;
    }

    private function chunkAlreadyRecorded(CampaignSite $row, int $chunkId): bool
    {
        $key = (string) $chunkId;
        $results = $row->chunk_results ?? [];
        $failed = $row->failed_links_chunks_data ?? [];

        return array_key_exists($key, $results) || array_key_exists($key, $failed);
    }

    private function linksInChunk(CampaignSite $site, int $chunkId): int
    {
        return $this->assignment->countLinksForSiteChunk(
            (int) $site->campaign_id,
            (int) $site->id,
            $chunkId,
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function normalizedChunkCounts(int $successLinks, int $failedLinks, int $chunkSize): array
    {
        $chunkSize = max(0, $chunkSize);
        $successLinks = max(0, min($chunkSize, $successLinks));
        $failedLinks = max(0, min($chunkSize, $failedLinks));

        if ($successLinks + $failedLinks > $chunkSize) {
            $failedLinks = $chunkSize - $successLinks;
        }

        if ($successLinks + $failedLinks < $chunkSize) {
            $failedLinks += $chunkSize - $successLinks - $failedLinks;
        }

        return [$successLinks, $failedLinks];
    }

    private function rollUpCampaign(int $campaignId, int $successLinks, int $failedLinks): void
    {
        if ($successLinks === 0 && $failedLinks === 0) {
            return;
        }

        $updates = [];

        if ($successLinks > 0) {
            $updates['success_count'] = DB::raw('success_count + '.(int) $successLinks);
        }

        if ($failedLinks > 0) {
            $updates['failed_count'] = DB::raw('failed_count + '.(int) $failedLinks);
        }

        $updates['processed_count'] = DB::raw('processed_count + '.(int) ($successLinks + $failedLinks));

        Campaign::query()->whereKey($campaignId)->update($updates);
    }

    private function maybeCompleteSite(CampaignSite $row): void
    {
        $row->refresh();

        if ($row->completed_at !== null) {
            return;
        }

        if ($this->pendingChunkIds($row) !== []) {
            return;
        }

        $attributes = [
            'completed_at' => now(),
            'next_attempt_at' => null,
            'last_error' => null,
        ];

        if ((int) $row->failed_links === 0) {
            $attributes['chunk_results'] = null;
        }

        $row->forceFill($attributes)->save();
    }

    private function maybeCompleteCampaign(int $campaignId): void
    {
        $open = CampaignSite::query()
            ->where('campaign_id', $campaignId)
            ->whereNull('completed_at')
            ->exists();

        if ($open) {
            return;
        }

        Campaign::query()
            ->whereKey($campaignId)
            ->whereNull('completed_at')
            ->update(['completed_at' => now()]);
    }
}
