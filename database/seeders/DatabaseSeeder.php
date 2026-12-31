<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\User;
use App\Services\UserWebhookService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $user = User::query()->firstOrNew([
            'email' => 'developmentnew37@gmail.com',
        ]);

        $isNew = ! $user->exists;

        $user->forceFill([
            'name' => 'Super Admin',
            'role' => 'super_admin',
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);

        if ($isNew) {
            $user->password = 'password';
        }

        $user->save();

        app(UserWebhookService::class)->ensureFor($user);

        if (! Category::query()->where('is_default', true)->exists()) {
            $category = Category::query()->firstOrNew([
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

        if (! DB::table('groups')->where('id', 1)->exists()) {
            DB::statement(
                'insert into groups (id, name, slug, description, total_domains, is_default, user_id, created_at, updated_at) overriding system value values (1, ?, ?, null, 0, true, ?, current_timestamp, current_timestamp)',
                ['Default', 'default', $user->id],
            );

            DB::statement("select setval(pg_get_serial_sequence('groups', 'id'), (select max(id) from groups))");
        }

        $this->call(CampaignDefaultsSeeder::class);
        $this->call(WpDefaultsSeeder::class);
    }
}
