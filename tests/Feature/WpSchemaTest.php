<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\CampaignCategory;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Link;
use App\Models\User;
use App\Models\WpBatch;
use App\Models\WpBatchDomain;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpLink;
use App\Support\DomainHost;
use Database\Seeders\WpDefaultsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WpSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp_tables_exist_separately_from_batches_and_campaigns(): void
    {
        foreach ([
            'wp_categories',
            'wp_groups',
            'wp_domains',
            'wp_imports',
            'wp_batches',
            'wp_links',
            'wp_batch_domains',
            'wp_batch_link_removals',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' table is missing.');
        }

        $this->assertTrue(Schema::hasTable('batches'));
        $this->assertTrue(Schema::hasTable('links'));
        $this->assertTrue(Schema::hasTable('domains'));
        $this->assertTrue(Schema::hasTable('campaigns'));
        $this->assertFalse(Schema::hasTable('wp_batch_link_updates'));
        $this->assertFalse(Schema::hasColumn('wp_batches', 'links_per_site'));
        $this->assertTrue(Schema::hasColumn('wp_links', 'chunk_id'));
        $this->assertFalse(Schema::hasColumn('wp_links', 'assigned_sites'));
        $this->assertTrue(Schema::hasColumns('wp_domains', [
            'show_hidden_links',
            'visibility_error',
            'visibility_checked_at',
            'block_inspect',
            'inspect_error',
            'inspect_checked_at',
            'bots_only',
            'bots_only_error',
            'bots_only_checked_at',
        ]));
    }

    public function test_wp_domain_api_url_accepts_512_characters(): void
    {
        $apiUrl = str_pad('https://wp-long.test/', 512, 'a');

        $domain = WpDomain::factory()->create([
            'name' => 'wp-long.test',
            'api_url' => $apiUrl,
        ]);

        $this->assertSame(512, strlen($domain->api_url));
        $this->assertDatabaseHas('wp_domains', [
            'id' => $domain->id,
            'api_url' => $apiUrl,
        ]);
    }

    public function test_wp_domain_api_url_rejects_more_than_512_characters(): void
    {
        $this->expectException(QueryException::class);

        WpDomain::factory()->create([
            'name' => 'wp-too-long.test',
            'api_url' => str_pad('https://wp-too-long.test/', 513, 'a'),
        ]);
    }

    public function test_wp_defaults_are_seeded_separately_from_other_workspaces(): void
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

        $campaignCategory = CampaignCategory::factory()->for($user)->create([
            'name' => 'Default',
            'slug' => 'campaign-default',
            'description' => null,
        ]);
        $campaignCategory->forceFill(['is_default' => true])->save();

        $this->seed(WpDefaultsSeeder::class);

        $this->assertDatabaseHas('wp_categories', [
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('wp_groups', [
            'id' => 1,
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'user_id' => $user->id,
        ]);
        $this->assertSame(1, WpCategory::query()->where('is_default', true)->count());
        $this->assertSame(1, WpGroup::query()->where('is_default', true)->count());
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
        $this->assertDatabaseHas('campaign_categories', [
            'id' => $campaignCategory->id,
            'is_default' => true,
        ]);
    }

    public function test_wp_batch_rows_stay_in_wp_tables(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'total_links' => 2,
            'total_domains' => 1,
        ]);
        $link = WpLink::factory()->for($user)->create([
            'wp_batch_id' => $batch->id,
            'chunk_id' => 1,
        ]);
        $domain = WpDomain::factory()->for($user)->create();
        $batchDomain = WpBatchDomain::factory()->for($user)->create([
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
            'total_links' => 2,
        ]);

        $this->assertSame('wp_batches', $batch->getTable());
        $this->assertSame('wp_links', $link->getTable());
        $this->assertSame('wp_batch_domains', $batchDomain->getTable());
        $this->assertNotSame((new Batch)->getTable(), $batch->getTable());
        $this->assertNotSame((new Link)->getTable(), $link->getTable());
        $this->assertDatabaseHas('wp_batches', ['id' => $batch->id]);
        $this->assertDatabaseHas('wp_links', [
            'id' => $link->id,
            'wp_batch_id' => $batch->id,
            'chunk_id' => 1,
        ]);
        $this->assertDatabaseHas('wp_batch_domains', [
            'id' => $batchDomain->id,
            'wp_batch_id' => $batch->id,
            'wp_domain_id' => $domain->id,
            'total_links' => 2,
        ]);
        $this->assertDatabaseMissing('batches', ['slug' => $batch->slug]);
        $this->assertDatabaseMissing('links', ['link' => $link->link]);
    }

    public function test_wp_domain_name_stays_unique_inside_wp_domains(): void
    {
        $host = 'wp-only.test';

        WpDomain::factory()->create([
            'name' => $host,
            'api_url' => 'https://'.$host.'/wp-json/pbn-hidden-link-manager/v1/status',
        ]);

        $this->expectException(QueryException::class);

        WpDomain::factory()->create([
            'name' => $host,
            'api_url' => 'https://'.$host.'/wp-json/pbn-hidden-link-manager/v1/status-other',
        ]);
    }

    public function test_same_host_can_exist_in_domains_and_wp_domains_at_schema_level(): void
    {
        $user = User::factory()->create();
        $host = 'shared-wp-site.test';

        $domain = Domain::factory()->create([
            'name' => $host,
            'api_url' => DomainHost::statusUrl($host),
            'user_id' => $user->id,
        ]);

        $wpDomain = WpDomain::factory()->create([
            'name' => $host,
            'api_url' => 'https://'.$host.'/wp-json/pbn-hidden-link-manager/v1/status',
            'user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('domains', [
            'id' => $domain->id,
            'name' => $host,
        ]);
        $this->assertDatabaseHas('wp_domains', [
            'id' => $wpDomain->id,
            'name' => $host,
        ]);
        $this->assertNotSame($domain->getTable(), $wpDomain->getTable());
    }
}
