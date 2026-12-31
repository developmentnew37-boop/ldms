<?php

namespace App\Services;

use App\Jobs\RemoveBatchLinksFromDomain;
use App\Models\Batch;
use App\Models\BatchLinkRemoval;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

class RetryFailedLinkRemovals
{
    /**
     * @param  list<int>|null  $onlyDomainIds
     */
    public function handle(Batch $batch, ?array $onlyDomainIds = null): int
    {
        $domainIds = [];

        DB::transaction(function () use ($batch, $onlyDomainIds, &$domainIds): void {
            /** @var Batch|null $locked */
            $locked = Batch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->hasActiveLinkRemoval()) {
                return;
            }

            $query = BatchLinkRemoval::query()
                ->where('batch_id', $locked->id)
                ->where('status', 'failed')
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('domain_id', $onlyDomainIds);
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

                $domainIds[] = (int) $row->domain_id;
            }

            $locked->forceFill(['deletion_status' => 'removing_links'])->save();
        });

        $domainIds = array_values(array_unique($domainIds));

        foreach ($domainIds as $domainId) {
            RemoveBatchLinksFromDomain::dispatch((int) $batch->id, $domainId);
        }

        if ($domainIds !== []) {
            app(CoalesceBatchRemoteDeleteUpdates::class)->push((int) $batch->id);
        }

        return count($domainIds);
    }
}
