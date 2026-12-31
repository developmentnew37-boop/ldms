<?php

namespace Tests\Feature;

use App\Jobs\CheckWpDomainConnection;
use App\Jobs\ProcessDomainImport;
use App\Jobs\ProcessWpDomainImport;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class WpDomainImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_queues_a_wp_import(): void
    {
        $this->defaults();
        $user = User::factory()->create();
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($user)->post(route('admin.wp-domains.import'), [
            'file' => $this->uploadedSpreadsheet([
                ['domain', 'api_url', 'api_key'],
                ['alpha.example', 'https://alpha.example/api', 'test-key'],
            ], 'wp-domains-import.xlsx'),
        ], [
            'Accept' => 'application/json',
        ])->assertCreated()
            ->assertJsonPath('message', 'Import queued.')
            ->assertJsonPath('import.status', WpImport::STATUS_IMPORTING);

        $import = WpImport::query()->firstOrFail();
        $this->assertNotNull($import->stored_path);
        Storage::disk('local')->assertExists($import->stored_path);
        $this->assertDatabaseCount('imports', 0);
        Queue::assertPushed(
            ProcessWpDomainImport::class,
            fn (ProcessWpDomainImport $job): bool => $job->importId === $import->id && $job->queue === 'wp-imports',
        );
        Queue::assertNotPushed(ProcessDomainImport::class);
    }

    public function test_process_import_skips_a_host_already_used_by_link_batches_and_rebuilds_the_wp_status_url(): void
    {
        [$wpCategory, $wpGroup] = $this->defaults();
        $user = User::factory()->create();
        $batchOwner = User::factory()->create(['role' => 'super_admin']);
        $batchCategory = Category::factory()->for($batchOwner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
        ]);
        $batchGroup = Group::factory()->for($batchOwner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'total_domains' => 1,
        ]);
        Domain::factory()->for($user)->create([
            'name' => 'shared.example',
            'api_url' => 'https://shared.example/api/status',
            'category_id' => $batchCategory->id,
            'group_id' => $batchGroup->id,
        ]);
        Queue::fake([CheckWpDomainConnection::class]);
        Storage::fake('local');

        $path = 'wp-imports/'.$user->id.'/1-fixture.xlsx';
        Storage::disk('local')->put($path, file_get_contents($this->spreadsheetPath([
            ['domain', 'api_url', 'api_key', 'category', 'group'],
            ['shared.example', 'https://shared.example/api', 'wp-key', 'default', 'default'],
            ['wp-only.example', 'https://wp-only.example/api/status', 'wp-key-two', '', ''],
        ])));

        $import = $user->wpImports()->create([
            'filename' => 'rows.xlsx',
            'stored_path' => $path,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => WpImport::STATUS_IMPORTING,
        ]);

        (new ProcessWpDomainImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(WpImport::STATUS_SUCCESS, $import->status);
        $this->assertSame(1, $import->rows_imported);
        $this->assertSame(1, $import->rows_skipped);
        $this->assertDatabaseMissing('wp_domains', ['name' => 'shared.example']);
        $this->assertDatabaseHas('wp_domains', [
            'name' => 'wp-only.example',
            'api_url' => 'https://wp-only.example/wp-json/pbn-hidden-link-manager/v1/status',
            'wp_category_id' => $wpCategory->id,
            'wp_group_id' => $wpGroup->id,
        ]);
        $this->assertDatabaseCount('domains', 1);
        $this->assertDatabaseHas('domains', ['name' => 'shared.example']);
        $this->assertSame(1, WpDomain::query()->count());
    }

    public function test_other_user_cannot_view_or_delete_a_wp_import(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $import = WpImport::factory()->for($owner)->create([
            'filename' => 'owner-import.xlsx',
            'status' => WpImport::STATUS_SUCCESS,
        ]);

        $this->actingAs($other)
            ->getJson(route('admin.wp-domains.imports.show', $import))
            ->assertNotFound();

        $this->actingAs($other)
            ->deleteJson(route('admin.wp-domains.imports.destroy', $import))
            ->assertNotFound();

        $this->assertDatabaseHas('wp_imports', ['id' => $import->id]);
    }

    /**
     * @return array{0: WpCategory, 1: WpGroup}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = WpCategory::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = WpGroup::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
            'total_domains' => 0,
        ]);

        return [$category, $group];
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function uploadedSpreadsheet(array $rows, string $name): UploadedFile
    {
        return new UploadedFile($this->spreadsheetPath($rows), $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function spreadsheetPath(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ldms-campaign-import-').'.xlsx';
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }
}
