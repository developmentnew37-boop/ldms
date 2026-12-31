<?php

namespace App\Services;

use App\Jobs\DeleteBatchFromDomain;
use App\Models\Batch;
use App\Models\BatchDomain;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

class RetryFailedRemoteWipe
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

            if ($locked === null || ! $locked->hasActiveRemoteDelete()) {
                return;
            }

            $query = BatchDomain::query()
                ->where('batch_id', $locked->id)
                ->where('remote_delete_status', 'failed')
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('domain_id', $onlyDomainIds);
            }

            $failed = $query->get();

            if ($failed->isEmpty()) {
                return;
            }

            $locked->forceFill(['deletion_status' => 'deleting_remote'])->save();

            foreach ($failed as $batchDomain) {
                $batchDomain->forceFill([
                    'remote_delete_status' => 'pending',
                    'remote_delete_error' => null,
                    'remote_delete_attempts' => 0,
                    'next_attempt_at' => null,
                ])->save();

                $domainIds[] = (int) $batchDomain->domain_id;
            }
        });

        foreach ($domainIds as $domainId) {
            DeleteBatchFromDomain::dispatch((int) $batch->id, $domainId);
        }

        if ($domainIds !== []) {
            app(CoalesceBatchRemoteDeleteUpdates::class)->push((int) $batch->id);
        }

        return count($domainIds);
    }
}
