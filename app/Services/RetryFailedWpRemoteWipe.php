<?php

namespace App\Services;

use App\Jobs\DeleteWpBatchFromDomain;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Support\CoalesceWpBatchRemoteDeleteUpdates;
use Illuminate\Support\Facades\DB;

class RetryFailedWpRemoteWipe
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

            if ($locked === null || ! $locked->hasActiveRemoteDelete()) {
                return;
            }

            $query = WpBatchDomain::query()
                ->where('wp_batch_id', $locked->id)
                ->where('remote_delete_status', 'failed')
                ->orderBy('id')
                ->lockForUpdate();

            if ($onlyDomainIds !== null) {
                $query->whereIn('wp_domain_id', $onlyDomainIds);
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

                $domainIds[] = (int) $batchDomain->wp_domain_id;
            }
        });

        foreach ($domainIds as $domainId) {
            DeleteWpBatchFromDomain::dispatch((int) $batch->id, $domainId);
        }

        if ($domainIds !== []) {
            app(CoalesceWpBatchRemoteDeleteUpdates::class)->push((int) $batch->id);
        }

        return count($domainIds);
    }
}
