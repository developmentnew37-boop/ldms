<?php

namespace Tests\Feature;

use App\Events\DomainImportsUpdated;
use App\Jobs\FlushDomainImportBroadcasts;
use App\Models\Import;
use App\Models\User;
use App\Support\CoalesceDomainImportUpdates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DomainImportBroadcastTest extends TestCase
{
    use RefreshDatabase;

    public function test_coalesce_schedules_flush_on_broadcasts_queue(): void
    {
        $user = User::factory()->create();
        $import = Import::factory()->for($user)->create([
            'status' => Import::STATUS_IMPORTING,
            'total_rows' => 10,
            'rows_imported' => 2,
            'rows_skipped' => 0,
        ]);

        Queue::fake();

        app(CoalesceDomainImportUpdates::class)->push((int) $import->id);

        Queue::assertPushedOn('broadcasts', FlushDomainImportBroadcasts::class);
        Queue::assertPushed(FlushDomainImportBroadcasts::class, function (FlushDomainImportBroadcasts $job) use ($user): bool {
            return $job->userId === (int) $user->id;
        });
        Queue::assertPushed(FlushDomainImportBroadcasts::class, function (FlushDomainImportBroadcasts $job): bool {
            return $job->userId === null;
        });
    }

    public function test_flush_broadcasts_import_progress_payload(): void
    {
        $user = User::factory()->create();
        $import = Import::factory()->for($user)->create([
            'filename' => 'sites.xlsx',
            'status' => Import::STATUS_IMPORTING,
            'total_rows' => 20,
            'rows_imported' => 7,
            'rows_skipped' => 1,
        ]);

        Queue::fake();
        Event::fake([DomainImportsUpdated::class]);

        $coalesce = app(CoalesceDomainImportUpdates::class);
        $coalesce->push((int) $import->id);

        (new FlushDomainImportBroadcasts((int) $user->id))->handle($coalesce);

        Event::assertDispatched(DomainImportsUpdated::class, function (DomainImportsUpdated $event) use ($user, $import): bool {
            if ($event->userId !== (int) $user->id || count($event->imports) !== 1) {
                return false;
            }

            $payload = $event->imports[0];

            return (int) $payload['id'] === (int) $import->id
                && $payload['status'] === Import::STATUS_IMPORTING
                && (int) $payload['rows_imported'] === 7
                && ! array_key_exists('owner', $payload);
        });
    }

    public function test_admin_flush_includes_owner_name(): void
    {
        $user = User::factory()->create(['name' => 'Import Owner']);
        $import = Import::factory()->for($user)->create([
            'status' => Import::STATUS_SUCCESS,
            'total_rows' => 5,
            'rows_imported' => 5,
            'rows_skipped' => 0,
        ]);

        Queue::fake();
        Event::fake([DomainImportsUpdated::class]);

        $coalesce = app(CoalesceDomainImportUpdates::class);
        $coalesce->push((int) $import->id);

        (new FlushDomainImportBroadcasts(null))->handle($coalesce);

        Event::assertDispatched(DomainImportsUpdated::class, function (DomainImportsUpdated $event): bool {
            return $event->userId === null
                && count($event->imports) === 1
                && ($event->imports[0]['owner'] ?? null) === 'Import Owner';
        });
    }
}
