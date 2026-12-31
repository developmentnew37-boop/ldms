<?php

namespace App\Support;

use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\BatchLinkRemoval;
use App\Models\BatchLinkUpdate;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Deletion-wave timeline and exclusive leftover-site buckets for drawer, analysis, and broadcasts.
 *
 * Wipe and domain-remove use loaded batch_domains. Link-remove / URL-update count unique domain_id.
 * Classify leftover reason from stored error phrases, not HTTP codes.
 */
class PresentBatchDeletionProgress
{
    /**
     * @var list<string>
     */
    private const BUCKETS = [
        'failed',
        'running',
        'host_pressure',
        'offline',
        'soft_error',
        'retry_wait',
        'waiting',
    ];

    /**
     * @return array{
     *     started_at: string|null,
     *     last_site_finished_at: string|null,
     *     sites_done: int,
     *     sites_total: int,
     *     sites_left: int,
     *     waiting: int,
     *     running: int,
     *     retry_wait: int,
     *     host_pressure: int,
     *     offline: int,
     *     soft_error: int,
     *     failed: int,
     *     summary: string
     * }|null
     */
    public static function from(Batch $batch): ?array
    {
        if (! $batch->hasActiveDeletionWork()) {
            return null;
        }

        if ($batch->hasActiveLinkRemoval()) {
            return self::fromLinkGroups(
                $batch,
                RemoteDeleteAggregates::linkProgressGroups(
                    (new BatchLinkRemoval)->getTable(),
                    'batch_id',
                    (int) $batch->id,
                    'domain_id',
                ),
            );
        }

        if ($batch->hasActiveLinkUpdate()) {
            return self::fromLinkGroups(
                $batch,
                RemoteDeleteAggregates::linkProgressGroups(
                    (new BatchLinkUpdate)->getTable(),
                    'batch_id',
                    (int) $batch->id,
                    'domain_id',
                ),
            );
        }

        return self::fromBatchDomains($batch);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fromBatchDomains(Batch $batch): array
    {
        if (! $batch->relationLoaded('batchDomains')) {
            return self::fromBatchDomainGroups($batch);
        }

        $domains = $batch->batchDomains;
        $domainRemoval = $batch->hasActiveDomainRemoval();
        $leftover = [];
        $done = 0;
        $lastFinished = null;

        foreach ($domains as $batchDomain) {
            $status = $batchDomain->remote_delete_status;

            if ($domainRemoval && $status === null) {
                continue;
            }

            if ($status === 'succeeded') {
                $done++;
                $lastFinished = self::later($lastFinished, $batchDomain->remote_deleted_at);

                continue;
            }

            $leftover[] = self::bucketForRow(
                $status,
                $batchDomain->remote_delete_error,
                $batchDomain->next_attempt_at,
            );
        }

        $left = count($leftover);
        $total = (int) ($batch->deletion_sites_total ?? 0);

        if ($total < 1) {
            $total = $domainRemoval ? $left + $done : $domains->count();
        }

        if ($domainRemoval) {
            $done = max(0, $total - $left);

            if ($done > 0) {
                $lastFinished = self::later($lastFinished, $batch->updated_at);
            }
        } else {
            $done = max(0, $total - $left);
        }

        return self::payload($batch, $done, $total, $left, self::countBuckets($leftover), $lastFinished);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fromBatchDomainGroups(Batch $batch): array
    {
        $groups = RemoteDeleteAggregates::domainProgressGroups(
            (new BatchDomain)->getTable(),
            'batch_id',
            (int) $batch->id,
        );
        $domainRemoval = $batch->hasActiveDomainRemoval();
        $leftover = [];
        $done = 0;
        $domainCount = 0;
        $lastFinished = null;

        foreach ($groups as $group) {
            $count = (int) $group->group_count;
            $domainCount += $count;
            $status = $group->remote_delete_status;

            if ($domainRemoval && $status === null) {
                continue;
            }

            if ($status === 'succeeded') {
                $done += $count;
                $lastFinished = self::later($lastFinished, self::parseTime($group->last_deleted_at));

                continue;
            }

            $bucket = self::bucketForRow(
                $status,
                $group->remote_delete_error,
                RemoteDeleteAggregates::nextAttemptAtForBucket($group->attempt_is_future),
            );

            for ($i = 0; $i < $count; $i++) {
                $leftover[] = $bucket;
            }
        }

        $left = count($leftover);
        $total = (int) ($batch->deletion_sites_total ?? 0);

        if ($total < 1) {
            $total = $domainRemoval ? $left + $done : $domainCount;
        }

        if ($domainRemoval) {
            $done = max(0, $total - $left);

            if ($done > 0) {
                $lastFinished = self::later($lastFinished, $batch->updated_at);
            }
        } else {
            $done = max(0, $total - $left);
        }

        return self::payload($batch, $done, $total, $left, self::countBuckets($leftover), $lastFinished);
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return array<string, mixed>
     */
    private static function fromLinkGroups(Batch $batch, Collection $groups): array
    {
        $byDomain = $groups->groupBy(fn (object $group): int => (int) $group->domain_id);
        $leftover = [];
        $done = 0;
        $lastFinished = null;

        foreach ($byDomain as $domainGroups) {
            $allSucceeded = $domainGroups->every(
                fn (object $group): bool => $group->status === 'succeeded',
            );

            if ($allSucceeded) {
                $done++;

                foreach ($domainGroups as $group) {
                    $lastFinished = self::later($lastFinished, self::parseTime($group->last_updated_at));
                }

                continue;
            }

            $worst = null;

            foreach ($domainGroups as $group) {
                if ($group->status === 'succeeded') {
                    continue;
                }

                $bucket = self::bucketForRow(
                    $group->status,
                    $group->last_error,
                    RemoteDeleteAggregates::nextAttemptAtForBucket($group->attempt_is_future),
                );

                if ($worst === null || self::bucketRank($bucket) < self::bucketRank($worst)) {
                    $worst = $bucket;
                }
            }

            $leftover[] = $worst ?? 'waiting';
        }

        $left = count($leftover);
        $total = (int) ($batch->deletion_sites_total ?? 0);

        if ($total < 1) {
            $total = $byDomain->count();
        }

        $done = max(0, $total - $left);

        return self::payload($batch, $done, $total, $left, self::countBuckets($leftover), $lastFinished);
    }

    /**
     * @param  list<string>  $leftover
     * @return array<string, int>
     */
    private static function countBuckets(array $leftover): array
    {
        $counts = array_fill_keys(self::BUCKETS, 0);

        foreach ($leftover as $bucket) {
            if (isset($counts[$bucket])) {
                $counts[$bucket]++;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, int>  $buckets
     * @return array<string, mixed>
     */
    private static function payload(
        Batch $batch,
        int $done,
        int $total,
        int $left,
        array $buckets,
        mixed $lastFinished,
    ): array {
        $item = [
            'started_at' => $batch->deletion_started_at?->clone()->utc()->toIso8601String(),
            'last_site_finished_at' => self::iso($lastFinished),
            'sites_done' => $done,
            'sites_total' => $total,
            'sites_left' => $left,
            'waiting' => $buckets['waiting'],
            'running' => $buckets['running'],
            'retry_wait' => $buckets['retry_wait'],
            'host_pressure' => $buckets['host_pressure'],
            'offline' => $buckets['offline'],
            'soft_error' => $buckets['soft_error'],
            'failed' => $buckets['failed'],
        ];

        $item['summary'] = self::summary($item);

        return $item;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private static function summary(array $progress): string
    {
        $parts = [
            $progress['sites_done'].' of '.$progress['sites_total'].' sites done',
            $progress['sites_left'].' left',
        ];

        $labels = [
            'waiting' => 'waiting',
            'running' => 'running',
            'retry_wait' => 'retry wait',
            'host_pressure' => 'host pressure',
            'offline' => 'offline',
            'soft_error' => 'soft error',
            'failed' => 'failed',
        ];

        foreach ($labels as $key => $label) {
            $count = (int) $progress[$key];

            if ($count > 0) {
                $parts[] = $count.' '.$label;
            }
        }

        return implode(' · ', $parts);
    }

    private static function bucketForRow(?string $status, ?string $error, mixed $nextAttemptAt): string
    {
        if ($status === 'failed') {
            return 'failed';
        }

        if ($status === 'running') {
            return 'running';
        }

        $error = (string) $error;

        if ($error !== '' && str_contains($error, 'resource pressure')) {
            return 'host_pressure';
        }

        if ($error !== '' && (
            str_contains($error, 'timed out')
            || str_contains($error, 'could not be reached')
            || str_contains($error, 'could not be resolved')
            || str_contains($error, 'HTTP 522')
        )) {
            return 'offline';
        }

        if ($error !== '') {
            return 'soft_error';
        }

        if ($nextAttemptAt instanceof CarbonInterface && $nextAttemptAt->isFuture()) {
            return 'retry_wait';
        }

        return 'waiting';
    }

    private static function bucketRank(string $bucket): int
    {
        $rank = array_search($bucket, self::BUCKETS, true);

        return $rank === false ? count(self::BUCKETS) : $rank;
    }

    private static function parseTime(mixed $value): mixed
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value);
    }

    private static function later(mixed $current, mixed $candidate): mixed
    {
        if (! $candidate instanceof CarbonInterface) {
            return $current;
        }

        if (! $current instanceof CarbonInterface || $candidate->gt($current)) {
            return $candidate;
        }

        return $current;
    }

    private static function iso(mixed $value): ?string
    {
        if (! $value instanceof CarbonInterface) {
            return null;
        }

        return Carbon::parse($value)->utc()->toIso8601String();
    }
}
