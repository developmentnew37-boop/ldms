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
        Schema::create('links', function (Blueprint $table) {

            // BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            // Link Information
            $table->string('keyword', 1000);
            $table->string('link', 1000);

            // Nofollow - Default FALSE
            $table->boolean('nofollow')
                ->default(false);

            // Foreign Key Columns
            $table->foreignId('batch_id');
            $table->foreignId('user_id');

            // Chunk Number
            $table->integer('chunk_id');

            // PostgreSQL JSONB
            $table->jsonb('extra_data')->nullable();

            // Timestamps
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            // Batch Foreign Key - ON DELETE CASCADE
            $table->foreign('batch_id', 'fk_links_batch')
                ->references('id')
                ->on('batches')
                ->cascadeOnDelete();

            // User Foreign Key - ON DELETE RESTRICT
            $table->foreign('user_id', 'fk_batches_links_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            // Composite UNIQUE Constraint
            $table->unique(
                ['batch_id', 'link'],
                'uq_batch_link'
            );
        });

        // PostgreSQL CHECK Constraint
        DB::statement('
        ALTER TABLE links
        ADD CONSTRAINT chk_links_chunk_id
        CHECK (chunk_id > 0)
    ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('links');
    }
};
