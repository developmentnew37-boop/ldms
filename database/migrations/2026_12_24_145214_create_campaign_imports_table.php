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
        Schema::create('campaign_imports', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->text('filename');
            $table->text('stored_path')->nullable();

            $table->integer('total_rows')->default(0);
            $table->integer('rows_imported')->default(0);
            $table->integer('rows_skipped')->default(0);

            $table->string('status', 255)
                ->default('importing');

            $table->foreignId('user_id');

            $table->foreign('user_id', 'fk_campaign_import_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);
        });

        DB::statement('
        ALTER TABLE campaign_imports
        ADD CONSTRAINT chk_campaign_import_total_rows
        CHECK (total_rows >= 0)
        ');

        DB::statement('
            ALTER TABLE campaign_imports
            ADD CONSTRAINT chk_campaign_import_rows_imported
            CHECK (rows_imported >= 0)
        ');

        DB::statement('
            ALTER TABLE campaign_imports
            ADD CONSTRAINT chk_campaign_import_rows_skipped
            CHECK (rows_skipped >= 0)
        ');

        DB::statement("
            ALTER TABLE campaign_imports
            ADD CONSTRAINT chk_campaign_import_status
            CHECK (
                status IN ('failed', 'success', 'importing')
            )
        ");

        DB::statement("
            ALTER TABLE campaign_imports
            ADD CONSTRAINT chk_campaign_import_rows
            CHECK (
                (
                    status = 'success'
                    AND total_rows = rows_imported + rows_skipped
                )
                OR
                (
                    status IN ('importing', 'failed')
                    AND rows_imported + rows_skipped <= total_rows
                )
            )
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_imports');
    }
};
