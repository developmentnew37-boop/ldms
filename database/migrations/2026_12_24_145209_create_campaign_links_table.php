<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('campaign_links', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('keyword', 1000);
            $table->string('link', 1000);
            $table->boolean('nofollow')->default(false);

            $table->foreignId('campaign_id');
            $table->foreignId('user_id');

            $table->jsonb('extra_data')->nullable();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('campaign_id', 'fk_campaign_links_campaign')
                ->references('id')
                ->on('campaigns')
                ->cascadeOnDelete();

            $table->foreign('user_id', 'fk_campaign_links_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['campaign_id', 'link'],
                'uq_campaign_link'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_links');
    }
};
