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
        Schema::create('batch_domains', function (Blueprint $table) {

            // PostgreSQL BIGINT GENERATED ALWAYS AS IDENTITY
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            // Foreign Key Columns
            $table->foreignId('batch_id');
            $table->foreignId('domain_id');
            $table->foreignId('user_id');

            // Chunk Counters
            $table->integer('total_chunks')->default(0);
            $table->integer('completed_chunks')->default(0);
            $table->integer('failed_chunks')->default(0);

            // Link Counters
            $table->integer('total_links')->default(0);
            $table->integer('completed_links')->default(0);
            $table->integer('failed_links')->default(0);

            // Failed Chunks / Links Metadata
            $table->jsonb('failed_links_chunks_data')->nullable();

            // Retry Attempts
            $table->integer('attempts')->default(0);

            // Completion Timestamp
            $table->timestampTz('completed_at')->nullable();

            // Timestamps
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            // User Foreign Key - ON DELETE RESTRICT
            $table->foreign('user_id', 'fk_batch_domain_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            // Batch Foreign Key - ON DELETE CASCADE
            $table->foreign('batch_id', 'fk_batch_domain_batch')
                ->references('id')
                ->on('batches')
                ->cascadeOnDelete();

            // Domain Foreign Key - ON DELETE RESTRICT
            $table->foreign('domain_id', 'fk_batch_domain_domain')
                ->references('id')
                ->on('domains')
                ->restrictOnDelete();

            // Composite UNIQUE: One domain per batch
            $table->unique(
                ['batch_id', 'domain_id'],
                'uq_batch_domain'
            );
        });

        // CHECK: All counters must be non-negative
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
            ALTER TABLE batch_domains
            ADD CONSTRAINT chk_batch_domains_{$column}
            CHECK ({$column} >= 0)
        ");
        }

        // CHECK: Completed + Failed chunks <= Total chunks
        DB::statement('
        ALTER TABLE batch_domains
        ADD CONSTRAINT chk_chunk_counts
        CHECK (
            completed_chunks + failed_chunks <= total_chunks
        )
    ');

        // CHECK: Completed + Failed links <= Total links
        DB::statement('
        ALTER TABLE batch_domains
        ADD CONSTRAINT chk_link_counts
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
        Schema::dropIfExists('batch_domains');
    }
};
