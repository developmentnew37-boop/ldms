<?php

use App\Models\CampaignDomain;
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
        Schema::create('campaign_domains', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('name', 255)->unique();
            $table->string('api_url', 255)->unique();
            $table->text('api_key');

            $table->foreignId('user_id');
            $table->foreignId('campaign_category_id');
            $table->foreignId('campaign_group_id');

            $table->string('notes', 500)->nullable();

            $table->string('connection_status', 32)
                ->default(CampaignDomain::CONNECTION_CHECKING);

            $table->integer('last_error')->nullable();
            $table->text('last_health_error')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->integer('consecutive_failures')->default(0);
            $table->timestampTz('cooldown_until')->nullable();
            $table->unsignedTinyInteger('check_attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('check_started_at')->nullable();
            $table->unsignedInteger('check_generation')->default(0);

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('user_id', 'fk_campaign_domain_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('campaign_category_id', 'fk_campaign_domain_category')
                ->references('id')
                ->on('campaign_categories')
                ->restrictOnDelete();

            $table->foreign('campaign_group_id', 'fk_campaign_domain_group')
                ->references('id')
                ->on('campaign_groups')
                ->restrictOnDelete();

            $table->index('connection_status', 'campaign_domains_connection_status_index');
            $table->index(['user_id', 'connection_status'], 'campaign_domains_user_id_connection_status_index');
            $table->index('last_error', 'campaign_domains_last_error_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_domains');
    }
};
