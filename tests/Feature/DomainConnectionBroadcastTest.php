<?php

namespace Tests\Feature;

use App\Jobs\FlushDomainConnectionBroadcasts;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Support\CoalesceDomainConnectionUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DomainConnectionBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_coalesce_schedules_flush_on_broadcasts_queue(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = Domain::factory()->for($user)->create([
            'category_id' => $category->id,
            'group_id' => $group->id,
            'connection_status' => Domain::CONNECTION_CHECKING,
            'check_generation' => 2,
        ]);

        Queue::fake();

        app(CoalesceDomainConnectionUpdates::class)->push($domain);

        Queue::assertPushedOn('broadcasts', FlushDomainConnectionBroadcasts::class);
        Queue::assertPushed(FlushDomainConnectionBroadcasts::class, function (FlushDomainConnectionBroadcasts $job) use ($user): bool {
            return $job->userId === (int) $user->id;
        });
        Queue::assertPushed(FlushDomainConnectionBroadcasts::class, function (FlushDomainConnectionBroadcasts $job): bool {
            return $job->userId === null;
        });
    }

    public function test_flush_pulls_unique_domain_dtos(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $first = Domain::factory()->for($user)->create([
            'name' => 'one.example.test',
            'api_url' => 'https://one.example.test/api/status',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'connection_status' => Domain::CONNECTION_CHECKING,
            'check_generation' => 1,
        ]);
        $second = Domain::factory()->for($user)->create([
            'name' => 'two.example.test',
            'api_url' => 'https://two.example.test/api/status',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'connection_status' => Domain::CONNECTION_CONNECTED,
            'check_generation' => 3,
        ]);

        // Sync queue would run delayed flush immediately and empty the buffer.
        Queue::fake();

        $coalesce = app(CoalesceDomainConnectionUpdates::class);
        $coalesce->push($first);
        $first->forceFill(['check_generation' => 4])->save();
        $coalesce->push($first->fresh(['category', 'group', 'user']));
        $coalesce->push($second);

        $domains = $coalesce->pull((int) $user->id);

        $this->assertCount(2, $domains);
        $byId = collect($domains)->keyBy('id');
        $this->assertSame(4, $byId[$first->id]['check_generation']);
        $this->assertSame(3, $byId[$second->id]['check_generation']);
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
}
