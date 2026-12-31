<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\BatchLinkRemoval;
use App\Models\BatchLinkUpdate;
use App\Models\Domain;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Locally abandons unfinished link-remove or link-update rows for one site so a
 * stuck remote cannot block the wave. Does not call the remote API.
 */
class ForceAbandonBatchLinkOperation
{
    public function __construct(
        private FinalizeBatchLinkRemoval $finalizeRemoval,
        private FinalizeBatchLinkUpdate $finalizeUpdate,
    ) {}

    /**
     * @return array{mode: 'removal'|'update', domain_name: string, abandoned: int}
     */
    public function handle(Batch $batch, Domain $domain): array
    {
        if ($batch->hasActiveLinkRemoval()) {
            return $this->abandonRemovals($batch, $domain);
        }

        if ($batch->hasActiveLinkUpdate()) {
            return $this->abandonUpdates($batch, $domain);
        }

        throw new RuntimeException('Link remove/update work is not active for this batch.');
    }

    /**
     * @return array{mode: 'removal', domain_name: string, abandoned: int}
     */
    private function abandonRemovals(Batch $batch, Domain $domain): array
    {
        $rows = BatchLinkRemoval::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->whereIn('status', ['pending', 'running'])
            ->get();

        if ($rows->isEmpty()) {
            throw new RuntimeException('This site has no pending or running link removals to abandon.');
        }

        $abandoned = 0;

        DB::transaction(function () use ($rows, &$abandoned): void {
            foreach ($rows as $row) {
                $row->forceFill([
                    'status' => 'failed',
                    'last_error' => 'Abandoned by operator.',
                    'next_attempt_at' => null,
                ])->save();
                $abandoned++;
            }
        });

        $this->finalizeRemoval->syncWaveStatus((int) $batch->id);
        app(CoalesceBatchRemoteDeleteUpdates::class)->push((int) $batch->id, (int) $domain->id);

        return [
            'mode' => 'removal',
            'domain_name' => $domain->name ?: 'domain-'.$domain->id,
            'abandoned' => $abandoned,
        ];
    }

    /**
     * @return array{mode: 'update', domain_name: string, abandoned: int}
     */
    private function abandonUpdates(Batch $batch, Domain $domain): array
    {
        $rows = BatchLinkUpdate::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->whereIn('status', ['pending', 'running'])
            ->get();

        if ($rows->isEmpty()) {
            throw new RuntimeException('This site has no pending or running link URL updates to abandon.');
        }

        $abandoned = 0;

        DB::transaction(function () use ($rows, &$abandoned): void {
            foreach ($rows as $row) {
                $row->forceFill([
                    'status' => 'failed',
                    'last_error' => 'Abandoned by operator.',
                    'next_attempt_at' => null,
                ])->save();
                $abandoned++;
            }
        });

        $this->finalizeUpdate->syncWaveStatus((int) $batch->id);
        app(CoalesceBatchRemoteDeleteUpdates::class)->push((int) $batch->id, (int) $domain->id);

        return [
            'mode' => 'update',
            'domain_name' => $domain->name ?: 'domain-'.$domain->id,
            'abandoned' => $abandoned,
        ];
    }
}
