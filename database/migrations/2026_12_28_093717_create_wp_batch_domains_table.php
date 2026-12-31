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
        Schema::create('wp_batch_domains', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->foreignId('wp_batch_id');
            $table->foreignId('wp_domain_id');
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

            $table->foreign('user_id', 'fk_wp_batch_domain_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('wp_batch_id', 'fk_wp_batch_domain_batch')
                ->references('id')
                ->on('wp_batches')
                ->cascadeOnDelete();

            $table->foreign('wp_domain_id', 'fk_wp_batch_domain_domain')
                ->references('id')
                ->on('wp_domains')
                ->restrictOnDelete();

            $table->unique(
                ['wp_batch_id', 'wp_domain_id'],
                'uq_wp_batch_domain'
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
            ALTER TABLE wp_batch_domains
            ADD CONSTRAINT chk_wp_batch_domains_{$column}
            CHECK ({$column} >= 0)
        ");
        }

        DB::statement('
        ALTER TABLE wp_batch_domains
        ADD CONSTRAINT chk_wp_batch_chunk_counts
        CHECK (
            completed_chunks + failed_chunks <= total_chunks
        )
    ');

        DB::statement('
        ALTER TABLE wp_batch_domains
        ADD CONSTRAINT chk_wp_batch_link_counts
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
        Schema::dropIfExists('wp_batch_domains');
    }
};
