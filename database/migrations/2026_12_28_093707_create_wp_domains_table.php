<?php

use App\Models\WpDomain;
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
        Schema::create('wp_domains', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('name', 255)->unique();
            $table->string('api_url', 512)->unique();
            $table->text('api_key');

            $table->foreignId('user_id');
            $table->foreignId('wp_category_id');
            $table->foreignId('wp_group_id');

            $table->string('notes', 500)->nullable();

            $table->string('connection_status', 32)
                ->default(WpDomain::CONNECTION_CHECKING);

            $table->integer('last_error')->nullable();
            $table->text('last_health_error')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->integer('consecutive_failures')->default(0);
            $table->timestampTz('cooldown_until')->nullable();
            $table->unsignedTinyInteger('check_attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('check_started_at')->nullable();
            $table->unsignedInteger('check_generation')->default(0);

            $table->boolean('show_hidden_links')->nullable();
            $table->text('visibility_error')->nullable();
            $table->timestampTz('visibility_checked_at')->nullable();

            $table->boolean('block_inspect')->nullable();
            $table->text('inspect_error')->nullable();
            $table->timestampTz('inspect_checked_at')->nullable();

            $table->boolean('bots_only')->nullable();
            $table->text('bots_only_error')->nullable();
            $table->timestampTz('bots_only_checked_at')->nullable();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('user_id', 'fk_wp_domain_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('wp_category_id', 'fk_wp_domain_category')
                ->references('id')
                ->on('wp_categories')
                ->restrictOnDelete();

            $table->foreign('wp_group_id', 'fk_wp_domain_group')
                ->references('id')
                ->on('wp_groups')
                ->restrictOnDelete();

            $table->index('connection_status', 'wp_domains_connection_status_index');
            $table->index(['user_id', 'connection_status'], 'wp_domains_user_id_connection_status_index');
            $table->index('last_error', 'wp_domains_last_error_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wp_domains');
    }
};
