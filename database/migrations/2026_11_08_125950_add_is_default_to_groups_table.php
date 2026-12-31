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
        Schema::table('groups', function (Blueprint $table) {
            $table->boolean('is_default')->default(false);
        });

        DB::statement('create unique index groups_one_default on groups (is_default) where is_default');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('drop index if exists groups_one_default');

        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn('is_default');
        });
    }
};
