<?php

use App\Models\Domain;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('connection_status', 32)
                ->default(Domain::CONNECTION_CHECKING)
                ->after('notes');

            $table->index('connection_status', 'domains_connection_status_index');
            $table->index(['user_id', 'connection_status'], 'domains_user_id_connection_status_index');
            $table->index('last_error', 'domains_last_error_index');
        });

        Domain::query()->orderBy('id')->chunkById(200, function ($domains): void {
            foreach ($domains as $domain) {
                $status = $domain->connectionStatusFromHealth();

                if ($domain->connection_status === $status) {
                    continue;
                }

                $domain->forceFill(['connection_status' => $status])->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropIndex('domains_connection_status_index');
            $table->dropIndex('domains_user_id_connection_status_index');
            $table->dropIndex('domains_last_error_index');
            $table->dropColumn('connection_status');
        });
    }
};
