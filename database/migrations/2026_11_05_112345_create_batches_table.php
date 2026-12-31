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
        Schema::create('batches', function (Blueprint $table) {

            // BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            // Batch Information
            $table->string('name', 255);
            $table->string('slug', 510)->unique();
            $table->text('description')->nullable();

            // Chunk Size
            $table->integer('chunksize')->default(100);

            // Batch Totals
            $table->integer('total_links');
            $table->integer('total_domains');

            // Processing Counters
            $table->integer('processed_count')->default(0);
            $table->integer('success_count')->default(0);
            $table->integer('failed_count')->default(0);

            // Batch Start & Completion
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();

            // User Foreign Key
            $table->foreignId('user_id');

            $table->foreign('user_id', 'fk_batches_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            // Timestamps
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);
        });

        // CHECK: Chunk size must be positive
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batches_chunksize
            CHECK (chunksize > 0)
        ');

        // CHECK: Total links must be positive
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batches_total_links
            CHECK (total_links > 0)
        ');

        // CHECK: Total domains must be positive
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batches_total_domains
            CHECK (total_domains > 0)
        ');

        // CHECK: Processed count cannot be negative
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batches_processed_count
            CHECK (processed_count >= 0)
        ');

        // CHECK: Success count cannot be negative
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batches_success_count
            CHECK (success_count >= 0)
        ');

        // CHECK: Failed count cannot be negative
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batches_failed_count
            CHECK (failed_count >= 0)
        ');

        // CHECK: Processed = Success + Failed
        DB::statement('
            ALTER TABLE batches
            ADD CONSTRAINT chk_batch_counts
            CHECK (
                processed_count = success_count + failed_count
            )
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('batches');
    }
};
