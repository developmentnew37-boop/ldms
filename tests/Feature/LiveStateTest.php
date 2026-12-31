<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Models\WpBatch;
use App\Support\PresentBatchProgress;
use App\Support\PresentBatchRemoteDelete;
use App\Support\PresentCampaignProgress;
use App\Support\PresentCampaignRemoteDelete;
use App\Support\PresentWpBatchProgress;
use App\Support\PresentWpBatchRemoteDelete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LiveStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_guest_json_request_to_batch_live_state_returns_401(): void
    {
        $this->getJson(route('admin.batches.live-state', ['ids' => '1']))
            ->assertUnauthorized();
    }

    public function test_guest_json_request_to_campaign_live_state_returns_401(): void
    {
        $this->getJson(route('admin.campaigns.live-state', ['ids' => '1']))
            ->assertUnauthorized();
    }

    public function test_guest_json_request_to_wp_batch_live_state_returns_401(): void
    {
        $this->getJson(route('admin.wp-batches.live-state', ['ids' => '1']))
            ->assertUnauthorized();
    }

    public function test_guest_is_redirected_from_batch_analysis_domains(): void
    {
        $batch = Batch::factory()->create();

        $this->get(route('admin.batches.analysis.domains', $batch))
            ->assertRedirect(route('login'));
    }

    public function test_owner_can_load_batch_live_state(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 2,
            'total_domains' => 3,
            'success_count' => 1,
            'processed_count' => 1,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.batches.live-state', ['ids' => (string) $batch->id]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $batch->id)
            ->assertJsonPath('progress.0.success_count', 1)
            ->assertJsonPath('progress.0.delivery_total', 6)
            ->assertJsonMissingPath('progress.0.owner')
            ->assertJsonPath('remote_delete.0.id', $batch->id)
            ->assertJsonPath('remote_delete.0.removed', false);
    }

    public function test_owner_can_load_campaign_live_state_from_array_ids(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'total_links' => 2,
            'success_count' => 2,
            'processed_count' => 2,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.campaigns.live-state', ['ids' => [$campaign->id]]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $campaign->id)
            ->assertJsonPath('progress.0.success_count', 2)
            ->assertJsonMissingPath('progress.0.owner')
            ->assertJsonPath('remote_delete.0.id', $campaign->id)
            ->assertJsonPath('remote_delete.0.removed', false);
    }

    public function test_owner_can_load_wp_batch_live_state(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create([
            'failed_count' => 1,
            'processed_count' => 1,
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.live-state', ['ids' => (string) $batch->id]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $batch->id)
            ->assertJsonPath('progress.0.failed_count', 1)
            ->assertJsonMissingPath('progress.0.owner')
            ->assertJsonPath('remote_delete.0.id', $batch->id)
            ->assertJsonPath('remote_delete.0.removed', false);
    }

    public function test_admin_batch_live_state_includes_owner(): void
    {
        $owner = User::factory()->create(['name' => 'Batch Owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = Batch::factory()->for($owner)->create();

        $this->actingAs($admin)
            ->getJson(route('admin.batches.live-state', ['ids' => (string) $batch->id]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $batch->id)
            ->assertJsonPath('progress.0.owner', 'Batch Owner')
            ->assertJsonPath('remote_delete.0.owner', 'Batch Owner');
    }

    public function test_editor_does_not_receive_another_users_batch_live_state(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create(['role' => 'editor']);
        $own = Batch::factory()->for($editor)->create(['total_links' => 10, 'success_count' => 4, 'processed_count' => 4]);
        $foreign = Batch::factory()->for($owner)->create(['total_links' => 10, 'success_count' => 9, 'processed_count' => 9]);

        $response = $this->actingAs($editor)
            ->getJson(route('admin.batches.live-state', [
                'ids' => $own->id.','.$foreign->id,
            ]))
            ->assertOk();

        $progressIds = collect($response->json('progress'))->pluck('id')->all();
        $remoteIds = collect($response->json('remote_delete'))->pluck('id')->all();

        $this->assertSame([$own->id], $progressIds);
        $this->assertSame([$own->id], $remoteIds);
        $this->assertSame(4, $response->json('progress.0.success_count'));
        $this->assertNotContains($foreign->id, $progressIds);
        $this->assertNotContains($foreign->id, $remoteIds);
    }

    public function test_editor_does_not_receive_another_users_campaign_live_state(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create(['role' => 'editor']);
        $foreign = Campaign::factory()->for($owner)->create();

        $this->actingAs($editor)
            ->getJson(route('admin.campaigns.live-state', ['ids' => (string) $foreign->id]))
            ->assertOk()
            ->assertJsonPath('progress', [])
            ->assertJsonPath('remote_delete', []);
    }

    public function test_missing_batch_ids_are_returned_as_removed(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create();
        $missingId = $batch->id + 99;

        $this->actingAs($user)
            ->getJson(route('admin.batches.live-state', [
                'ids' => $batch->id.','.$missingId,
            ]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $batch->id)
            ->assertJsonCount(1, 'progress')
            ->assertJsonPath('remote_delete.0.id', $batch->id)
            ->assertJsonPath('remote_delete.0.removed', false)
            ->assertJsonPath('remote_delete.1.id', $missingId)
            ->assertJsonPath('remote_delete.1.removed', true);
    }

    public function test_batch_live_state_rejects_more_than_fifty_ids(): void
    {
        $user = User::factory()->create();
        $ids = implode(',', range(1, 51));

        $this->actingAs($user)
            ->getJson(route('admin.batches.live-state', ['ids' => $ids]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);
    }

    public function test_batch_live_state_requires_ids(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson(route('admin.batches.live-state'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);
    }

    public function test_batch_live_state_matches_progress_presenter_shape(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 1,
            'total_domains' => 1,
        ]);

        $expected = PresentBatchProgress::from($batch->fresh(), false);
        $expectedRemote = PresentBatchRemoteDelete::broadcastFrom($batch->fresh(), false, []);

        $this->actingAs($user)
            ->getJson(route('admin.batches.live-state', ['ids' => (string) $batch->id]))
            ->assertOk()
            ->assertJsonPath('progress.0', $expected)
            ->assertJsonPath('remote_delete.0.id', $expectedRemote['id'])
            ->assertJsonPath('remote_delete.0.removed', false);
    }

    public function test_campaign_live_state_matches_progress_presenter_shape(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create();

        $expected = PresentCampaignProgress::from($campaign->fresh(), false);
        $expectedRemote = PresentCampaignRemoteDelete::broadcastFrom($campaign->fresh(), false, []);

        $this->actingAs($user)
            ->getJson(route('admin.campaigns.live-state', ['ids' => (string) $campaign->id]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $expected['id'])
            ->assertJsonPath('remote_delete.0.removed', $expectedRemote['removed']);
    }

    public function test_wp_batch_live_state_matches_progress_presenter_shape(): void
    {
        $user = User::factory()->create();
        $batch = WpBatch::factory()->for($user)->create();

        $expected = PresentWpBatchProgress::from($batch->fresh(), false);
        $expectedRemote = PresentWpBatchRemoteDelete::broadcastFrom($batch->fresh(), false, []);

        $this->actingAs($user)
            ->getJson(route('admin.wp-batches.live-state', ['ids' => (string) $batch->id]))
            ->assertOk()
            ->assertJsonPath('progress.0.id', $expected['id'])
            ->assertJsonPath('remote_delete.0.removed', $expectedRemote['removed']);
    }

    public function test_owner_can_load_batch_analysis_domains_json(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = $this->domainFor($user, $category, $group, [
            'name' => 'analysis-json.example.test',
            'api_url' => 'https://analysis-json.example.test/api/status',
        ]);

        $this->actingAs($user)->postJson(route('admin.batches.store'), [
            'name' => 'Domains json',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($user)
            ->getJson(route('admin.batches.analysis.domains', $batch))
            ->assertOk()
            ->assertJsonPath('domains.0.name', 'analysis-json.example.test')
            ->assertJsonPath('meta.q', '')
            ->assertJsonPath('meta.status', 'all')
            ->assertJsonPath('meta.per_page', 25);
    }

    public function test_editor_cannot_fetch_another_users_batch_analysis_domains(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $domain = $this->domainFor($owner, $category, $group);

        $this->actingAs($owner)->postJson(route('admin.batches.store'), [
            'name' => 'Private domains json',
            'chunksize' => 100,
            'domain_ids' => [$domain->id],
            'keywords' => 'alpha',
            'urls' => 'https://example.test/a',
        ])->assertCreated();

        $batch = Batch::query()->firstOrFail();

        $this->actingAs($editor)
            ->getJson(route('admin.batches.analysis.domains', $batch))
            ->assertNotFound();
    }

    /**
     * @return array{0: Category, 1: Group}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = Category::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = Group::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
            'total_domains' => 0,
        ]);

        return [$category, $group];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function domainFor(User $user, Category $category, Group $group, array $extra = []): Domain
    {
        return Domain::factory()->for($user)->create([
            'name' => 'aangankrafts.shop',
            'api_url' => 'https://aangankrafts.shop/api/status',
            'api_key' => 'secret-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            ...$extra,
        ]);
    }
}
