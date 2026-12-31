<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private array $tables = [
        'batch_domains' => ['domain_id', 'batch_id'],
        'wp_batch_domains' => ['wp_domain_id', 'wp_batch_id'],
        'campaign_sites' => ['campaign_domain_id', 'campaign_id'],
    ];

    public function up(): void
    {
        foreach ($this->tables as $name => [$domainColumn, $parentColumn]) {
            Schema::table($name, function (Blueprint $table): void {
                $table->timestampTz('distribution_claimed_at')->nullable();
                $table->string('distribution_claim_token', 64)->nullable();
            });

            DB::statement("CREATE INDEX idx_{$name}_open_distribution ON {$name} ({$domainColumn}, {$parentColumn}) WHERE completed_at IS NULL");
            DB::statement("CREATE INDEX idx_{$name}_distribution_claims ON {$name} (distribution_claimed_at) WHERE distribution_claim_token IS NOT NULL");
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->tables) as $name) {
            DB::statement("DROP INDEX IF EXISTS idx_{$name}_open_distribution");
            DB::statement("DROP INDEX IF EXISTS idx_{$name}_distribution_claims");

            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['distribution_claimed_at', 'distribution_claim_token']);
            });
        }
    }
};
