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
        Schema::create('wp_categories', function (Blueprint $table) {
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

            $table->foreign('user_id', 'fk_wp_category_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        DB::statement('create unique index wp_categories_one_default on wp_categories (is_default) where is_default');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('drop index if exists wp_categories_one_default');

        Schema::dropIfExists('wp_categories');
    }
};
