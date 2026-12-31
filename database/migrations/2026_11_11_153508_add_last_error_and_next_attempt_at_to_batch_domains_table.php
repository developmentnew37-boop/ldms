<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batch_domains', function (Blueprint $table) {
            $table->text('last_error')->nullable()->after('attempts');
            $table->timestampTz('next_attempt_at')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('batch_domains', function (Blueprint $table) {
            $table->dropColumn(['last_error', 'next_attempt_at']);
        });
    }
};
