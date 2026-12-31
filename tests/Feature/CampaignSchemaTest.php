<?php

namespace Tests\Feature;

use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Support\DomainHost;
use Database\Seeders\CampaignDefaultsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CampaignSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_campaign_tables_exist(): void
    {
        foreach ([
            'campaign_categories',
            'campaign_groups',
            'campaign_domains',
            'campaigns',
            'campaign_links',
            'campaign_sites',
            'campaign_link_removals',
            'campaign_link_updates',
            'campaign_imports',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' table is missing.');
        }

        $this->assertTrue(Schema::hasColumns('campaign_domains', [
            'show_hidden_links',
            'visibility_error',
            'visibility_checked_at',
        ]));
        $this->assertTrue(Schema::hasColumn('campaign_links', 'assigned_sites'));
        $this->assertFalse(Schema::hasTable('campaign_site_links'));
    }

    public function test_campaign_defaults_are_seeded_separately_from_link_batch_defaults(): void
    {
        $user = User::factory()->create();

        $category = Category::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'description' => null,
        ]);
        $category->forceFill(['is_default' => true])->save();

        $group = Group::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'default',
            'description' => null,
        ]);
        $group->forceFill(['is_default' => true])->save();

        $this->seed(CampaignDefaultsSeeder::class);

        $this->assertDatabaseHas('campaign_categories', [
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('campaign_groups', [
            'id' => 1,
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'user_id' => $user->id,
        ]);
        $this->assertSame(1, CampaignCategory::query()->where('is_default', true)->count());
        $this->assertSame(1, CampaignGroup::query()->where('is_default', true)->count());
        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'slug' => 'default',
            'is_default' => true,
        ]);
        $this->assertDatabaseHas('groups', [
            'id' => $group->id,
            'slug' => 'default',
            'is_default' => true,
        ]);
    }

    public function test_same_host_can_exist_in_domains_and_campaign_domains(): void
    {
        $user = User::factory()->create();
        $host = 'shared-site.test';

        $domain = Domain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
            'user_id' => $user->id,
        ]);

        $campaignDomain = CampaignDomain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
            'user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('domains', [
            'id' => $domain->id,
            'name' => $host,
        ]);
        $this->assertDatabaseHas('campaign_domains', [
            'id' => $campaignDomain->id,
            'name' => $host,
        ]);
        $this->assertNotSame($domain->getTable(), $campaignDomain->getTable());
    }

    public function test_campaign_domain_name_stays_unique_inside_campaign_domains(): void
    {
        $host = 'campaign-only.test';

        CampaignDomain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
        ]);

        $this->expectException(QueryException::class);

        CampaignDomain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
        ]);
    }

    public function test_link_batch_domain_name_stays_unique_inside_domains(): void
    {
        $host = 'batch-only.test';

        Domain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
        ]);

        $this->expectException(QueryException::class);

        Domain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
        ]);
    }

    public function test_campaign_horizon_queues_have_wait_thresholds(): void
    {
        $this->assertSame(60, config('horizon.waits')['redis:campaign-default']);
        $this->assertSame(60, config('horizon.waits')['redis:campaign-distribution']);
        $this->assertSame(60, config('horizon.waits')['redis:campaign-deletion']);
        $this->assertSame(60, config('horizon.waits')['redis:campaign-broadcasts']);
        $this->assertSame(60, config('horizon.waits')['redis:campaign-connections']);
        $this->assertSame(60, config('horizon.waits')['redis:campaign-imports']);
        $this->assertSame(['campaign-distribution'], config('horizon.defaults.supervisor-campaign-distribution.queue'));
        $this->assertSame('campaign-distribution', config('campaign_distribution.queue'));
        $this->assertSame('campaign-deletion', config('campaign_deletion.queue'));
        $this->assertSame(60, config('horizon.waits')['redis:batch-distribution']);
        $this->assertSame(['batch-distribution'], config('horizon.defaults.supervisor-batch-distribution.queue'));
    }
}
