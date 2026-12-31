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
        Schema::table('campaign_domains', function (Blueprint $table) {
            $table->boolean('show_hidden_links')->nullable();
            $table->text('visibility_error')->nullable();
            $table->timestampTz('visibility_checked_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_domains', function (Blueprint $table) {
            $table->dropColumn([
                'show_hidden_links',
                'visibility_error',
                'visibility_checked_at',
            ]);
        });
    }
};
