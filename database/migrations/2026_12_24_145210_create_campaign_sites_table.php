<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('campaign_sites', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->foreignId('campaign_id');
            $table->foreignId('campaign_domain_id');
            $table->foreignId('user_id');

            $table->integer('total_chunks')->default(0);
            $table->integer('completed_chunks')->default(0);
            $table->integer('failed_chunks')->default(0);

            $table->integer('total_links')->default(0);
            $table->integer('completed_links')->default(0);
            $table->integer('failed_links')->default(0);

            $table->jsonb('failed_links_chunks_data')->nullable();
            $table->jsonb('chunk_results')->nullable();

            $table->integer('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('completed_at')->nullable();

            $table->string('remote_delete_status')->nullable();
            $table->integer('remote_delete_expected')->default(0);
            $table->integer('remote_deleted_count')->default(0);
            $table->integer('remote_delete_attempts')->default(0);
            $table->text('remote_delete_error')->nullable();
            $table->timestampTz('remote_deleted_at')->nullable();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('user_id', 'fk_campaign_site_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('campaign_id', 'fk_campaign_site_campaign')
                ->references('id')
                ->on('campaigns')
                ->cascadeOnDelete();

            $table->foreign('campaign_domain_id', 'fk_campaign_site_domain')
                ->references('id')
                ->on('campaign_domains')
                ->restrictOnDelete();

            $table->unique(
                ['campaign_id', 'campaign_domain_id'],
                'uq_campaign_site'
            );
        });

        $counters = [
            'total_chunks',
            'completed_chunks',
            'failed_chunks',
            'total_links',
            'completed_links',
            'failed_links',
            'attempts',
        ];

        foreach ($counters as $column) {
            DB::statement("
            ALTER TABLE campaign_sites
            ADD CONSTRAINT chk_campaign_sites_{$column}
            CHECK ({$column} >= 0)
        ");
        }

        DB::statement('
        ALTER TABLE campaign_sites
        ADD CONSTRAINT chk_campaign_site_chunk_counts
        CHECK (
            completed_chunks + failed_chunks <= total_chunks
        )
    ');

        DB::statement('
        ALTER TABLE campaign_sites
        ADD CONSTRAINT chk_campaign_site_link_counts
        CHECK (
            completed_links + failed_links <= total_links
        )
    ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_sites');
    }
};
