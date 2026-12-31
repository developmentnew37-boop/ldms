<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\BatchDomain;
use App\Models\Domain;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Locally abandons a failed/exhausted remote wipe or domain-removal row so a
 * suspended site cannot block the batch forever. Does not call the remote API.
 */
class ForceAbandonBatchDomainRemoteDelete
{
    public function __construct(private SyncBatchDeletionWave $sync) {}

    /**
     * @return array{batch_deleted: bool, domain_name: string, mode: 'domain_removal'|'remote_wipe'}
     */
    public function handle(Batch $batch, Domain $domain): array
    {
        $removing = $batch->hasActiveDomainRemoval();
        $wiping = $batch->hasActiveRemoteDelete();

        if (! $removing && ! $wiping) {
            throw new RuntimeException('Deletion work is not active for this batch.');
        }

        $batchDomain = BatchDomain::query()
            ->where('batch_id', $batch->id)
            ->where('domain_id', $domain->id)
            ->first();

        if ($batchDomain === null) {
            throw new RuntimeException('This domain is not part of the batch.');
        }

        if (! $this->isEligible($batchDomain)) {
            throw new RuntimeException('This site is not eligible to abandon remote delete.');
        }

        $domainName = $domain->name ?: 'domain-'.$domain->id;

        if ($removing) {
            $batchDeleted = false;

            DB::transaction(function () use ($batchDomain, &$batchDeleted): void {
                BatchDomain::query()->whereKey($batchDomain->id)->delete();
                $batchDeleted = $this->sync->syncDomainRemoval((int) $batchDomain->batch_id);
            });

            return [
                'batch_deleted' => $batchDeleted,
                'domain_name' => $domainName,
                'mode' => 'domain_removal',
            ];
        }

        DB::transaction(function () use ($batchDomain): void {
            $locked = BatchDomain::query()->whereKey($batchDomain->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $locked->forceFill([
                'remote_delete_status' => 'succeeded',
                'remote_delete_error' => null,
                'next_attempt_at' => null,
                'remote_deleted_at' => $locked->remote_deleted_at ?? now(),
            ])->save();
        });

        $batchDeleted = $this->sync->syncRemoteWipe((int) $batch->id);

        return [
            'batch_deleted' => $batchDeleted,
            'domain_name' => $domainName,
            'mode' => 'remote_wipe',
        ];
    }

    public function isEligible(BatchDomain $batchDomain): bool
    {
        $status = $batchDomain->remote_delete_status;
        $maxAttempts = (int) config('batch_deletion.max_send_attempts', 5);
        $attempts = (int) $batchDomain->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }
}
