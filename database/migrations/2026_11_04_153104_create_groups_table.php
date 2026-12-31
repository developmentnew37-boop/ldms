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
        Schema::create('groups', function (Blueprint $table) {

            // BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            // Group Information
            $table->string('name', 255);
            $table->string('slug', 510)->unique();
            $table->text('description')->nullable();

            // Domain Counter
            $table->integer('total_domains')->default(0);

            // Foreign Key
            $table->foreignId('user_id');

            $table->foreign('user_id', 'fk_domain_group_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            // Timestamps
            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);
        });

        DB::statement('
            ALTER TABLE groups
            ADD CONSTRAINT chk_groups_total_domains
            CHECK (total_domains >= 0)
        ');

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};
