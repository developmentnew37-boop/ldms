<?php

namespace App\Services;

use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpDomain;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Locally abandons a failed/exhausted remote wipe or domain-removal row so a
 * suspended site cannot block the batch forever. Does not call the remote API.
 */
class ForceAbandonWpBatchDomainRemoteDelete
{
    public function __construct(private SyncWpBatchDeletionWave $sync) {}

    /**
     * @return array{batch_deleted: bool, domain_name: string, mode: 'domain_removal'|'remote_wipe'}
     */
    public function handle(WpBatch $batch, WpDomain $domain): array
    {
        $removing = $batch->hasActiveDomainRemoval();
        $wiping = $batch->hasActiveRemoteDelete();

        if (! $removing && ! $wiping) {
            throw new RuntimeException('Deletion work is not active for this batch.');
        }

        $batchDomain = WpBatchDomain::query()
            ->where('wp_batch_id', $batch->id)
            ->where('wp_domain_id', $domain->id)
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
                WpBatchDomain::query()->whereKey($batchDomain->id)->delete();
                $batchDeleted = $this->sync->syncDomainRemoval((int) $batchDomain->wp_batch_id);
            });

            return [
                'batch_deleted' => $batchDeleted,
                'domain_name' => $domainName,
                'mode' => 'domain_removal',
            ];
        }

        DB::transaction(function () use ($batchDomain): void {
            $locked = WpBatchDomain::query()->whereKey($batchDomain->id)->lockForUpdate()->first();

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

    public function isEligible(WpBatchDomain $batchDomain): bool
    {
        $status = $batchDomain->remote_delete_status;
        $maxAttempts = (int) config('wp_deletion.max_send_attempts', 5);
        $attempts = (int) $batchDomain->remote_delete_attempts;

        if ($status === 'failed') {
            return true;
        }

        return in_array($status, ['pending', 'running'], true) && $attempts >= $maxAttempts;
    }
}
