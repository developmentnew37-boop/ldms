<?php

namespace Database\Seeders;

use App\Models\CampaignCategory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CampaignDefaultsSeeder extends Seeder
{
    /**
     * Seed the default campaign category and group.
     */
    public function run(): void
    {
        $user = User::query()->orderBy('id')->first();

        if ($user === null) {
            return;
        }

        if (! CampaignCategory::query()->where('is_default', true)->exists()) {
            $category = CampaignCategory::query()->firstOrNew([
                'slug' => 'default',
            ]);

            $category->forceFill([
                'name' => 'Default',
                'slug' => 'default',
                'description' => null,
                'is_default' => true,
                'user_id' => $user->id,
            ]);

            $category->save();
        }

        if (! DB::table('campaign_groups')->where('id', 1)->exists()) {
            DB::statement(
                'insert into campaign_groups (id, name, slug, description, total_domains, is_default, user_id, created_at, updated_at) overriding system value values (1, ?, ?, null, 0, true, ?, current_timestamp, current_timestamp)',
                ['Default', 'default', $user->id],
            );

            DB::statement("select setval(pg_get_serial_sequence('campaign_groups', 'id'), (select max(id) from campaign_groups))");
        }
    }
}
