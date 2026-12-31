<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wp_batch_link_removals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wp_batch_id');
            $table->foreignId('wp_link_id');
            $table->foreignId('wp_domain_id');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();

            $table->foreign('wp_batch_id', 'fk_wp_batch_link_removals_batch')
                ->references('id')
                ->on('wp_batches')
                ->cascadeOnDelete();

            $table->foreign('wp_link_id', 'fk_wp_batch_link_removals_link')
                ->references('id')
                ->on('wp_links')
                ->cascadeOnDelete();

            $table->foreign('wp_domain_id', 'fk_wp_batch_link_removals_domain')
                ->references('id')
                ->on('wp_domains')
                ->restrictOnDelete();

            $table->unique(['wp_link_id', 'wp_domain_id'], 'uq_wp_batch_link_removal_link_domain');
            $table->index(['wp_batch_id', 'wp_domain_id', 'status'], 'idx_wp_batch_link_removals_batch_domain_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wp_batch_link_removals');
    }
};
