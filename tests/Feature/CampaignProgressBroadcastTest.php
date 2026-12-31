<?php

namespace Tests\Feature;

use App\Events\CampaignProgressUpdated;
use App\Jobs\FlushBatchProgressBroadcasts;
use App\Jobs\FlushCampaignProgressBroadcasts;
use App\Models\Batch;
use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Models\User;
use App\Support\CoalesceBatchProgressUpdates;
use App\Support\CoalesceCampaignProgressUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignProgressBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_coalesce_schedules_flush_on_campaign_broadcasts_queue(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'total_links' => 3,
            'total_domains' => 2,
            'links_per_site' => 2,
            'processed_count' => 1,
            'success_count' => 1,
            'failed_count' => 0,
            'started_at' => now(),
        ]);

        Queue::fake();

        app(CoalesceCampaignProgressUpdates::class)->push((int) $campaign->id);

        Queue::assertPushedOn('campaign-broadcasts', FlushCampaignProgressBroadcasts::class);
        Queue::assertNotPushed(FlushBatchProgressBroadcasts::class);
        Queue::assertPushed(FlushCampaignProgressBroadcasts::class, function (FlushCampaignProgressBroadcasts $job) use ($user): bool {
            return $job->userId === (int) $user->id;
        });
        Queue::assertPushed(FlushCampaignProgressBroadcasts::class, function (FlushCampaignProgressBroadcasts $job): bool {
            return $job->userId === null;
        });
    }

    public function test_flush_broadcasts_assigned_link_progress(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'name' => 'Assigned broadcast',
            'total_links' => 3,
            'total_domains' => 2,
            'links_per_site' => 2,
            'processed_count' => 2,
            'success_count' => 2,
            'failed_count' => 0,
            'started_at' => now(),
        ]);
        CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $user->id,
            'total_links' => 2,
        ]);
        CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $user->id,
            'total_links' => 2,
        ]);

        Queue::fake();

        $coalesce = app(CoalesceCampaignProgressUpdates::class);
        $coalesce->push((int) $campaign->id);

        Event::fake([CampaignProgressUpdated::class]);

        (new FlushCampaignProgressBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(CampaignProgressUpdated::class, function (CampaignProgressUpdated $event) use ($user, $campaign): bool {
            $row = collect($event->campaigns)->firstWhere('id', (int) $campaign->id);

            return $event->userId === (int) $user->id
                && is_array($row)
                && (int) $row['delivery_total'] === 4
                && (int) $row['processed_count'] === 2
                && $row['status'] === 'Processing'
                && array_key_exists('retryable_failed_domains', $row)
                && (int) $row['retryable_failed_domains'] === 0
                && ! array_key_exists('owner', $row);
        });
    }

    public function test_flush_broadcasts_retryable_failed_domain_count(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->for($user)->create([
            'name' => 'Retryable broadcast',
            'total_links' => 1,
            'total_domains' => 1,
            'processed_count' => 1,
            'success_count' => 0,
            'failed_count' => 1,
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        CampaignSite::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $user->id,
            'total_links' => 1,
            'failed_links' => 1,
            'failed_chunks' => 1,
            'completed_at' => now(),
            'failed_links_chunks_data' => [
                '1' => ['reason' => 'Invalid API key.', 'http_status' => 401],
            ],
        ]);

        Queue::fake();

        $coalesce = app(CoalesceCampaignProgressUpdates::class);
        $coalesce->push((int) $campaign->id);

        Event::fake([CampaignProgressUpdated::class]);

        (new FlushCampaignProgressBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(CampaignProgressUpdated::class, function (CampaignProgressUpdated $event) use ($campaign): bool {
            $row = collect($event->campaigns)->firstWhere('id', (int) $campaign->id);

            return is_array($row)
                && (int) $row['retryable_failed_domains'] === 1
                && $row['can_retry_failed'] === true;
        });
    }

    public function test_link_batch_progress_flush_stays_on_broadcasts_queue(): void
    {
        $user = User::factory()->create();
        $batch = Batch::factory()->for($user)->create([
            'total_links' => 2,
            'total_domains' => 1,
            'started_at' => now(),
        ]);

        Queue::fake();

        app(CoalesceBatchProgressUpdates::class)->push((int) $batch->id);

        Queue::assertPushedOn('broadcasts', FlushBatchProgressBroadcasts::class);
        Queue::assertNotPushed(FlushCampaignProgressBroadcasts::class);
    }
}
