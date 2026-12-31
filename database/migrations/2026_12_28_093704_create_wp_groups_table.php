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
        Schema::create('wp_groups', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->string('name', 255);
            $table->string('slug', 510)->unique();
            $table->text('description')->nullable();
            $table->integer('total_domains')->default(0);
            $table->boolean('is_default')->default(false);
            $table->foreignId('user_id');

            $table->foreign('user_id', 'fk_wp_group_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);
        });

        DB::statement('
            ALTER TABLE wp_groups
            ADD CONSTRAINT chk_wp_groups_total_domains
            CHECK (total_domains >= 0)
        ');

        DB::statement('create unique index wp_groups_one_default on wp_groups (is_default) where is_default');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('drop index if exists wp_groups_one_default');

        Schema::dropIfExists('wp_groups');
    }
};
