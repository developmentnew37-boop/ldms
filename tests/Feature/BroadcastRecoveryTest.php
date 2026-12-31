<?php

namespace Tests\Feature;

use App\Events\BatchProgressUpdated;
use App\Events\BatchRemoteDeleteUpdated;
use App\Events\DomainConnectionsUpdated;
use App\Jobs\FlushBatchProgressBroadcasts;
use App\Models\Batch;
use App\Models\Campaign;
use App\Models\CampaignSite;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Services\RetryFailedCampaignSites;
use App\Support\BroadcastPayloadSplitter;
use App\Support\CoalesceBatchProgressUpdates;
use App\Support\CoalesceBatchRemoteDeleteUpdates;
use App\Support\CoalescedBroadcasts;
use App\Support\CoalesceDomainConnectionUpdates;
use Closure;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class BroadcastRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Event::fake([BatchProgressUpdated::class, BatchRemoteDeleteUpdated::class, DomainConnectionsUpdated::class]);
    }

    public function test_keeps_one_waiting_flush_while_the_worker_is_delayed(): void
    {
        $batch = Batch::factory()->create();
        $coalesce = app(CoalesceBatchProgressUpdates::class);

        $coalesce->push((int) $batch->id);
        $this->travel(30)->seconds();
        $coalesce->push((int) $batch->id);

        Queue::assertPushed(FlushBatchProgressBroadcasts::class, 2);
    }

    public function test_push_does_not_throw_when_the_flush_cannot_be_queued(): void
    {
        $batch = Batch::factory()->create();
        Queue::shouldReceive('later')->andThrow(new RuntimeException('Redis is down.'));
        Log::spy();

        app(CoalesceBatchProgressUpdates::class)->push((int) $batch->id);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Could not queue realtime update.');
    }

    public function test_failed_flush_requeues_updates_for_a_later_attempt(): void
    {
        $batch = Batch::factory()->create();
        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);

        $coalesce->flush(null, null, $this->failingBuilder(), $this->progressEvent());

        Queue::assertPushed(FlushBatchProgressBroadcasts::class, 3);

        (new FlushBatchProgressBroadcasts(null))->handle($coalesce);

        Event::assertDispatchedTimes(BatchProgressUpdated::class, 1);
    }

    public function test_drops_updates_after_repeated_failures(): void
    {
        $batch = Batch::factory()->create();
        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);
        Log::spy();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $coalesce->flush(null, null, $this->failingBuilder(), $this->progressEvent());
        }

        $this->assertSame([], $coalesce->pullIds(null));
        Log::shouldHaveReceived('error')->once();
    }

    public function test_recovers_updates_abandoned_by_a_stopped_worker(): void
    {
        $batch = Batch::factory()->create();
        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $batch->id);
        $snapshot = [];

        $coalesce->flush(null, null, function () use (&$snapshot): array {
            foreach (array_keys(Cache::store()->getStore()->all()) as $key) {
                if (str_contains($key, 'in-flight') || str_contains($key, 'broadcast-recovery')) {
                    $snapshot[$key] = Cache::get($key);
                }
            }

            return [];
        }, $this->progressEvent());

        Cache::putMany($snapshot, 600);

        $this->artisan('broadcasts:recover')->assertSuccessful();

        $this->assertSame([(int) $batch->id], $coalesce->pullIds(null));
        $this->assertSame(0, CoalescedBroadcasts::recoverAbandoned());
    }

    public function test_second_flush_waits_for_the_running_one(): void
    {
        $first = Batch::factory()->create();
        $second = Batch::factory()->create();
        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $coalesce->push((int) $first->id);
        $overlapped = false;

        $coalesce->flush(null, null, function () use ($coalesce, $second, &$overlapped): array {
            $coalesce->push((int) $second->id);
            $coalesce->flush(null, null, function () use (&$overlapped): array {
                $overlapped = true;

                return [];
            }, $this->progressEvent());

            return [];
        }, $this->progressEvent());

        $this->assertFalse($overlapped);
        Queue::assertPushed(FlushBatchProgressBroadcasts::class, 5);
        $this->assertSame([(int) $second->id], $coalesce->pullIds(null));
    }

    public function test_retry_sends_only_unsent_pieces(): void
    {
        $coalesce = app(CoalesceBatchProgressUpdates::class);
        $batches = Batch::factory()->count(6)->create();
        $batches->each(fn (Batch $batch) => $coalesce->push((int) $batch->id));
        $sent = [];

        $coalesce->flush(null, null, fn (array $entries): array => $this->largeItems($entries), function (array $chunk) use (&$sent): BatchProgressUpdated {
            if ($chunk !== [] && $sent !== []) {
                throw new BroadcastException('Reverb is down.');
            }

            if ($chunk !== []) {
                $sent = array_column($chunk, 'id');
            }

            return new BatchProgressUpdated(null, $chunk);
        });

        $this->assertNotEmpty($sent);
        $this->assertEqualsCanonicalizing(array_values(array_diff($batches->modelKeys(), $sent)), $coalesce->pullIds(null));
    }

    public function test_recovery_keeps_newer_connection_snapshot(): void
    {
        $domain = $this->domain(['check_generation' => 1]);
        $coalesce = app(CoalesceDomainConnectionUpdates::class);
        $coalesce->push($domain);

        $coalesce->flush(null, null, function () use ($coalesce, $domain): array {
            $domain->forceFill(['check_generation' => 2])->save();
            $coalesce->push($domain);

            throw new BroadcastException('Reverb is down.');
        }, fn (array $chunk): DomainConnectionsUpdated => new DomainConnectionsUpdated(null, $chunk));

        $this->assertSame(2, $coalesce->pull(null)[0]['check_generation']);
    }

    public function test_recovery_keeps_removed_batch_removed(): void
    {
        $batch = Batch::factory()->create();
        $coalesce = app(CoalesceBatchRemoteDeleteUpdates::class);
        $coalesce->push((int) $batch->id, 7);

        $coalesce->flush(null, null, function () use ($coalesce, $batch): array {
            $coalesce->pushRemoved((int) $batch->id, (int) $batch->user_id);

            throw new BroadcastException('Reverb is down.');
        }, fn (array $chunk): BatchRemoteDeleteUpdated => new BatchRemoteDeleteUpdated(null, $chunk));

        $this->assertSame(['living' => [], 'removed' => [(int) $batch->id], 'dirtyDomains' => []], $coalesce->pull(null));
    }

    public function test_splitter_keeps_every_message_under_the_limit(): void
    {
        $items = array_map(fn (int $id): array => ['id' => $id, 'notes' => str_repeat('"a/', 100)], range(1, 100));
        $makeEvent = fn (array $chunk): DomainConnectionsUpdated => new DomainConnectionsUpdated(null, $chunk);

        $chunks = (new BroadcastPayloadSplitter($makeEvent))->split($items);

        $this->assertCount(100, array_merge(...$chunks));

        foreach ($chunks as $chunk) {
            $body = json_encode([
                'name' => 'DomainConnectionsUpdated',
                'data' => json_encode($makeEvent($chunk)->broadcastWith()),
                'channels' => ['private-admin.domains'],
            ]);
            $this->assertLessThanOrEqual(7000, strlen($body));
        }
    }

    public function test_splitter_shortens_errors_and_skips_oversized_items(): void
    {
        $chunks = (new BroadcastPayloadSplitter($this->progressEvent()))->split([
            ['id' => 1, 'visibility_error' => str_repeat('x', 20000)],
            ['id' => 2, 'name' => str_repeat('x', 20000)],
        ]);

        $this->assertCount(1, $chunks);
        $this->assertSame([1], array_column($chunks[0], 'id'));
        $this->assertLessThan(400, strlen($chunks[0][0]['visibility_error']));
    }

    public function test_sql_retry_count_matches_php_rules(): void
    {
        $campaign = Campaign::factory()->create();
        $cases = [
            [['1' => ['reason' => 'x']], null],
            [['1' => ['reason' => 'x']], ['1' => ['ok' => 1]]],
            [['1' => ['reason' => 'x'], '2' => ['reason' => 'y']], ['1' => ['ok' => 1]]],
            [['abc' => ['reason' => 'x']], null],
            [[['reason' => 'x'], ['reason' => 'y']], [['ok' => 1]]],
            [[['reason' => 'x']], ['0' => ['ok' => 1]]],
            [['01' => ['reason' => 'x']], ['1' => ['ok' => 1]]],
            [null, null],
            [[], null],
        ];

        foreach ($cases as [$failed, $results]) {
            CampaignSite::factory()->create([
                'campaign_id' => $campaign->id,
                'user_id' => $campaign->user_id,
                'failed_links' => 1,
                'completed_at' => now(),
                'failed_links_chunks_data' => $failed,
                'chunk_results' => $results,
            ]);
        }

        $service = app(RetryFailedCampaignSites::class);
        $expected = $service->retryableSiteCountFrom($campaign->sites()->get());

        $this->assertSame(4, $expected);
        $this->assertSame($expected, $service->retryableSiteCount($campaign->fresh()));
    }

    private function failingBuilder(): Closure
    {
        return fn (): array => throw new BroadcastException('Reverb is down.');
    }

    private function progressEvent(): Closure
    {
        return fn (array $chunk): BatchProgressUpdated => new BatchProgressUpdated(null, $chunk);
    }

    /**
     * @param  array<int, int>  $entries
     * @return list<array<string, mixed>>
     */
    private function largeItems(array $entries): array
    {
        return array_values(array_map(fn (int $id): array => ['id' => $id, 'name' => str_repeat('x', 2500)], $entries));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function domain(array $attributes): Domain
    {
        $owner = User::factory()->create(['role' => 'super_admin']);

        return Domain::factory()->for($owner)->create([
            'category_id' => Category::factory()->for($owner)->create()->id,
            'group_id' => Group::factory()->for($owner)->create()->id,
            ...$attributes,
        ]);
    }
}
