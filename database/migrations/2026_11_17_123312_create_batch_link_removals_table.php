<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('batch_link_removals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id');
            $table->foreignId('link_id');
            $table->foreignId('domain_id');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->foreign('batch_id', 'fk_batch_link_removals_batch')
                ->references('id')
                ->on('batches')
                ->cascadeOnDelete();

            $table->foreign('link_id', 'fk_batch_link_removals_link')
                ->references('id')
                ->on('links')
                ->cascadeOnDelete();

            $table->foreign('domain_id', 'fk_batch_link_removals_domain')
                ->references('id')
                ->on('domains')
                ->restrictOnDelete();

            $table->unique(['link_id', 'domain_id'], 'uq_batch_link_removal_link_domain');
            $table->index(['batch_id', 'domain_id', 'status'], 'idx_batch_link_removals_batch_domain_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('batch_link_removals');
    }
};
