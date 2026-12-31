<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_link_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id');
            $table->foreignId('campaign_link_id');
            $table->foreignId('campaign_domain_id');
            $table->text('from_url');
            $table->text('to_url');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();

            $table->foreign('campaign_id', 'fk_campaign_link_updates_campaign')
                ->references('id')
                ->on('campaigns')
                ->cascadeOnDelete();

            $table->foreign('campaign_link_id', 'fk_campaign_link_updates_link')
                ->references('id')
                ->on('campaign_links')
                ->cascadeOnDelete();

            $table->foreign('campaign_domain_id', 'fk_campaign_link_updates_domain')
                ->references('id')
                ->on('campaign_domains')
                ->restrictOnDelete();

            $table->unique(['campaign_link_id', 'campaign_domain_id'], 'uq_campaign_link_update_link_domain');
            $table->index(['campaign_id', 'campaign_domain_id', 'status'], 'idx_campaign_link_updates_campaign_domain_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_link_updates');
    }
};
