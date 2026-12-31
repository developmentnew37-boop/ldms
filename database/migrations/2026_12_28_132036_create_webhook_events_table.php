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
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->foreignId('user_id')->nullable();
            $table->string('action', 32);
            $table->string('hostname', 255)->nullable();
            $table->string('domain_type', 32)->nullable();
            $table->unsignedSmallInteger('http_status');
            $table->string('message', 500);
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('user_id', 'fk_webhook_event_user')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->index(['user_id', 'id'], 'webhook_events_user_id_id_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
