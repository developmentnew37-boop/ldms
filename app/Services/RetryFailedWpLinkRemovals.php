<?php

namespace App\Services;

use App\Jobs\RemoveWpBatchLinksFromDomain;
use App\Models\WpBatch;
use App\Models\WpBatchLinkRemoval;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

class RetryFailedWpLinkRemovals
{
    /**
     * @param  list<int>|null  $onlyDomainIds
     */
    public function handle(WpBatch $batch, ?array $onlyDomainIds = null): int
    {
        $domainIds = [];

        DB::transaction(function () use ($batch, $onlyDomainIds, &$domainIds): void {
            /** @var WpBatch|null $locked */
            $locked = WpBatch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->hasActiveLinkRemoval()) {
                return;
            }

            $query = WpBatchLinkRemoval::query()
                ->where('wp_batch_id', $locked->id)
                ->where('status', 'failed')
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('wp_domain_id', $onlyDomainIds);
            }

            $failed = $query->get();

            if ($failed->isEmpty()) {
                return;
            }

            foreach ($failed as $row) {
                $row->forceFill([
                    'status' => 'pending',
                    'attempts' => 0,
                    'last_error' => null,
                    'next_attempt_at' => null,
                ])->save();

                $domainIds[] = (int) $row->wp_domain_id;
            }

            $locked->forceFill(['deletion_status' => 'removing_links'])->save();
        });

        $domainIds = array_values(array_unique($domainIds));

        foreach ($domainIds as $domainId) {
            RemoveWpBatchLinksFromDomain::dispatch((int) $batch->id, $domainId);
        }

        if ($domainIds !== []) {
            app(CoalesceWpBatchRemoteDeleteUpdates::class)->push((int) $batch->id);
        }

        return count($domainIds);
    }
}
