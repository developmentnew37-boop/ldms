<?php

namespace App\Services;

use App\Models\WpBatch;
use App\Models\WpBatchLinkRemoval;
use App\Models\WpDomain;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Locally abandons unfinished link-remove rows for one site so a stuck remote
 * cannot block the wave. Does not call the remote API.
 */
class ForceAbandonWpBatchLinkOperation
{
    public function __construct(
        private FinalizeWpBatchLinkRemoval $finalizeRemoval,
    ) {}

    /**
     * @return array{mode: 'removal', domain_name: string, abandoned: int}
     */
    public function handle(WpBatch $batch, WpDomain $domain): array
    {
        if (! $batch->hasActiveLinkRemoval()) {
            throw new RuntimeException('Link remove work is not active for this batch.');
        }

        $rows = WpBatchLinkRemoval::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domain->id)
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
        app(CoalesceWpBatchRemoteDeleteUpdates::class)->push((int) $batch->id, (int) $domain->id);

        return [
            'mode' => 'removal',
            'domain_name' => $domain->name ?: 'domain-'.$domain->id,
            'abandoned' => $abandoned,
        ];
    }
}
