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
        Schema::create('wp_links', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('keyword', 1000);
            $table->string('link', 1000);
            $table->boolean('nofollow')->default(false);

            $table->foreignId('wp_batch_id');
            $table->foreignId('user_id');
            $table->integer('chunk_id');

            $table->jsonb('extra_data')->nullable();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('wp_batch_id', 'fk_wp_links_batch')
                ->references('id')
                ->on('wp_batches')
                ->cascadeOnDelete();

            $table->foreign('user_id', 'fk_wp_links_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['wp_batch_id', 'link'],
                'uq_wp_batch_link'
            );
        });

        DB::statement('
        ALTER TABLE wp_links
        ADD CONSTRAINT chk_wp_links_chunk_id
        CHECK (chunk_id > 0)
    ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wp_links');
    }
};
