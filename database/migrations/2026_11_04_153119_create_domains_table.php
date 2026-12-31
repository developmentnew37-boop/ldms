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
        Schema::create('domains', function (Blueprint $table) {
            // BIGINT GENERATED ALWAYS AS IDENTITY
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            // Domain Information
            $table->string('name', 255)->unique();
            $table->string('api_url', 255)->unique();
            $table->string('api_key', 1000);

            // Foreign Key Columns
            $table->foreignId('user_id');
            $table->foreignId('category_id')->default(1);
            $table->foreignId('group_id')->default(1);

            // Additional Information
            $table->string('notes', 500)->nullable();

            // Domain Health Tracking

            $table->integer('last_error')->nullable(); // error code
            $table->text('last_health_error')->nullable(); // error message
            $table->timestampTz('last_checked_at')->nullable(); // last checked at

            $table->integer('consecutive_failures')
                ->default(0); // consecutive failures

            $table->timestampTz('cooldown_until')->nullable(); // cool down counter

            // Timestamps
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            // User Foreign Key
            $table->foreign('user_id', 'fk_domain_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            // Category Foreign Key
            $table->foreign('category_id', 'fk_domain_category')
                ->references('id')
                ->on('categories')
                ->restrictOnDelete();

            // Group Foreign Key
            $table->foreign('group_id', 'fk_domain_group')
                ->references('id')
                ->on('groups')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('domains');
    }
};
