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
        Schema::create('wp_batches', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('name', 255);
            $table->string('slug', 510)->unique();
            $table->text('description')->nullable();

            $table->integer('chunksize')->default(100);

            $table->integer('total_links');
            $table->integer('total_domains');

            $table->integer('processed_count')->default(0);
            $table->integer('success_count')->default(0);
            $table->integer('failed_count')->default(0);

            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('last_auto_retried_at')->nullable();

            $table->string('deletion_status')->nullable();
            $table->timestampTz('deletion_started_at')->nullable();
            $table->unsignedInteger('deletion_sites_total')->nullable();

            $table->foreignId('user_id');

            $table->foreign('user_id', 'fk_wp_batches_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->index('last_auto_retried_at');
        });

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batches_chunksize
            CHECK (chunksize > 0)
        ');

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batches_total_links
            CHECK (total_links > 0)
        ');

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batches_total_domains
            CHECK (total_domains > 0)
        ');

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batches_processed_count
            CHECK (processed_count >= 0)
        ');

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batches_success_count
            CHECK (success_count >= 0)
        ');

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batches_failed_count
            CHECK (failed_count >= 0)
        ');

        DB::statement('
            ALTER TABLE wp_batches
            ADD CONSTRAINT chk_wp_batch_counts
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
        Schema::dropIfExists('wp_batches');
    }
};
