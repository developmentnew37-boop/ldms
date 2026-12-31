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
        Schema::create('campaign_categories', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('name', 255);
            $table->string('slug', 510)->unique();
            $table->string('description', 500)->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedBigInteger('user_id');

            $table->timestampTz('created_at')
                ->useCurrent();

            $table->timestampTz('updated_at')
                ->useCurrent();

            $table->foreign('user_id', 'fk_campaign_category_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        DB::statement('create unique index campaign_categories_one_default on campaign_categories (is_default) where is_default');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('drop index if exists campaign_categories_one_default');

        Schema::dropIfExists('campaign_categories');
    }
};
