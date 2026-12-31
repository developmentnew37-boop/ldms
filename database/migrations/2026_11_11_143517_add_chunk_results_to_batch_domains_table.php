<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batch_domains', function (Blueprint $table) {
            // Successful remote link_ids keyed by chunk_id (compact JSON).
            $table->jsonb('chunk_results')->nullable()->after('failed_links_chunks_data');
        });
    }

    public function down(): void
    {
        Schema::table('batch_domains', function (Blueprint $table) {
            $table->dropColumn('chunk_results');
        });
    }
};
