<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $table): void {
            $table->timestampTz('deletion_started_at')->nullable()->after('deletion_status');
            $table->unsignedInteger('deletion_sites_total')->nullable()->after('deletion_started_at');
        });

        $waves = DB::table('batches')
            ->whereNotNull('deletion_status')
            ->whereNull('deletion_started_at')
            ->get(['id', 'deletion_status', 'updated_at']);

        foreach ($waves as $wave) {
            DB::table('batches')->where('id', $wave->id)->update([
                'deletion_started_at' => $wave->updated_at,
                'deletion_sites_total' => $this->sitesTotalForWave((int) $wave->id, (string) $wave->deletion_status),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table): void {
            $table->dropColumn(['deletion_started_at', 'deletion_sites_total']);
        });
    }

    private function sitesTotalForWave(int $batchId, string $status): int
    {
        if (in_array($status, ['removing_domains', 'removing_domains_failed'], true)) {
            return (int) DB::table('batch_domains')
                ->where('batch_id', $batchId)
                ->whereNotNull('remote_delete_status')
                ->count();
        }

        if (in_array($status, ['removing_links', 'removing_links_failed'], true)) {
            return (int) DB::table('batch_link_removals')
                ->where('batch_id', $batchId)
                ->distinct()
                ->count('domain_id');
        }

        if (in_array($status, ['updating_links', 'updating_links_failed'], true)) {
            return (int) DB::table('batch_link_updates')
                ->where('batch_id', $batchId)
                ->distinct()
                ->count('domain_id');
        }

        return (int) DB::table('batch_domains')->where('batch_id', $batchId)->count();
    }
};
