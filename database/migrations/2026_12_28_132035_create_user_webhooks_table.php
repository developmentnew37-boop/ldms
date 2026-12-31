<?php

use App\Models\User;
use App\Services\UserWebhookService;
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
        Schema::create('user_webhooks', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->foreignId('user_id')->unique();
            $table->text('secret');
            $table->string('secret_hash', 64)->unique();
            $table->text('previous_secret')->nullable();
            $table->string('previous_secret_hash', 64)->nullable()->unique();
            $table->timestampTz('rotated_at');
            $table->timestampTz('previous_valid_until')->nullable();
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);
            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('user_id', 'fk_user_webhook_user')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });

        $webhooks = app(UserWebhookService::class);

        User::query()
            ->orderBy('id')
            ->each(function (User $user) use ($webhooks): void {
                $webhooks->ensureFor($user);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_webhooks');
    }
};
