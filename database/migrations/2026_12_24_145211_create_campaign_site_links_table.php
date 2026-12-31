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
        Schema::create('campaign_site_links', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->foreignId('campaign_id');
            $table->foreignId('campaign_site_id');
            $table->foreignId('campaign_link_id');
            $table->foreignId('campaign_domain_id');
            $table->foreignId('user_id');

            $table->integer('position');
            $table->integer('chunk_id');

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('campaign_id', 'fk_campaign_site_links_campaign')
                ->references('id')
                ->on('campaigns')
                ->cascadeOnDelete();

            $table->foreign('campaign_site_id', 'fk_campaign_site_links_site')
                ->references('id')
                ->on('campaign_sites')
                ->cascadeOnDelete();

            $table->foreign('campaign_link_id', 'fk_campaign_site_links_link')
                ->references('id')
                ->on('campaign_links')
                ->cascadeOnDelete();

            $table->foreign('campaign_domain_id', 'fk_campaign_site_links_domain')
                ->references('id')
                ->on('campaign_domains')
                ->restrictOnDelete();

            $table->foreign('user_id', 'fk_campaign_site_links_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['campaign_site_id', 'campaign_link_id'],
                'uq_campaign_site_link'
            );
        });

        DB::statement('
            ALTER TABLE campaign_site_links
            ADD CONSTRAINT chk_campaign_site_links_position
            CHECK (position > 0)
        ');

        DB::statement('
            ALTER TABLE campaign_site_links
            ADD CONSTRAINT chk_campaign_site_links_chunk_id
            CHECK (chunk_id > 0)
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_site_links');
    }
};
