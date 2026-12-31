<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->string('deletion_status')->nullable()->after('completed_at');
        });

        Schema::table('batch_domains', function (Blueprint $table) {
            $table->string('remote_delete_status')->nullable()->after('completed_at');
            $table->integer('remote_delete_expected')->default(0)->after('remote_delete_status');
            $table->integer('remote_deleted_count')->default(0)->after('remote_delete_expected');
            $table->integer('remote_delete_attempts')->default(0)->after('remote_deleted_count');
            $table->text('remote_delete_error')->nullable()->after('remote_delete_attempts');
            $table->timestampTz('remote_deleted_at')->nullable()->after('remote_delete_error');
        });
    }

    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->dropColumn('deletion_status');
        });

        Schema::table('batch_domains', function (Blueprint $table) {
            $table->dropColumn([
                'remote_delete_status',
                'remote_delete_expected',
                'remote_deleted_count',
                'remote_delete_attempts',
                'remote_delete_error',
                'remote_deleted_at',
            ]);
        });
    }
};
