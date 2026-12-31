<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $table): void {
            $table->timestampTz('last_auto_retried_at')->nullable()->after('completed_at');
            $table->index('last_auto_retried_at');
        });
    }

    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table): void {
            $table->dropIndex(['last_auto_retried_at']);
            $table->dropColumn('last_auto_retried_at');
        });
    }
};
