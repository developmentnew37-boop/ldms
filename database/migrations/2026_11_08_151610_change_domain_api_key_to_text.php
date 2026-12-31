<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('alter table domains alter column api_key type text');

        foreach (DB::table('domains')->select('id', 'api_key')->get() as $domain) {
            if (! is_string($domain->api_key) || str_starts_with($domain->api_key, 'eyJpdiI6')) {
                continue;
            }

            DB::table('domains')->where('id', $domain->id)->update([
                'api_key' => Crypt::encryptString($domain->api_key),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('alter table domains alter column api_key type varchar(1000)');
    }
};
