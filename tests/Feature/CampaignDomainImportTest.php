<?php

namespace Tests\Feature;

use App\Jobs\CheckCampaignDomainConnection;
use App\Jobs\ProcessCampaignDomainImport;
use App\Jobs\ProcessDomainImport;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\CampaignImport;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Models\WpDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CampaignDomainImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_queues_a_campaign_import(): void
    {
        $this->defaults();
        $user = User::factory()->create();
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($user)->post(route('admin.campaign-domains.import'), [
            'file' => $this->uploadedSpreadsheet([
                ['domain', 'api_url', 'api_key'],
                ['alpha.example', 'https://alpha.example/api', 'test-key'],
            ], 'campaign-domains-import.xlsx'),
        ], [
            'Accept' => 'application/json',
        ])->assertCreated()
            ->assertJsonPath('message', 'Import queued.')
            ->assertJsonPath('import.status', CampaignImport::STATUS_IMPORTING);

        $import = CampaignImport::query()->firstOrFail();
        $this->assertNotNull($import->stored_path);
        Storage::disk('local')->assertExists($import->stored_path);
        $this->assertDatabaseCount('imports', 0);
        Queue::assertPushed(
            ProcessCampaignDomainImport::class,
            fn (ProcessCampaignDomainImport $job): bool => $job->importId === $import->id && $job->queue === 'campaign-imports',
        );
        Queue::assertNotPushed(ProcessDomainImport::class);
    }

    public function test_process_import_writes_campaign_domains_and_allows_a_host_already_used_by_link_batches(): void
    {
        [$campaignCategory, $campaignGroup] = $this->defaults();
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
        Queue::fake([CheckCampaignDomainConnection::class]);
        Storage::fake('local');

        $path = 'campaign-imports/'.$user->id.'/1-fixture.xlsx';
        Storage::disk('local')->put($path, file_get_contents($this->spreadsheetPath([
            ['domain', 'api_url', 'api_key', 'category', 'group'],
            ['shared.example', 'https://shared.example/api', 'campaign-key', 'default', 'default'],
            ['campaign-only.example', 'https://campaign-only.example/api', 'campaign-key-two', '', ''],
        ])));

        $import = $user->campaignImports()->create([
            'filename' => 'rows.xlsx',
            'stored_path' => $path,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => CampaignImport::STATUS_IMPORTING,
        ]);

        (new ProcessCampaignDomainImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(CampaignImport::STATUS_SUCCESS, $import->status);
        $this->assertSame(2, $import->rows_imported);
        $this->assertDatabaseHas('campaign_domains', [
            'name' => 'shared.example',
            'campaign_category_id' => $campaignCategory->id,
            'campaign_group_id' => $campaignGroup->id,
        ]);
        $this->assertDatabaseHas('campaign_domains', ['name' => 'campaign-only.example']);
        $this->assertDatabaseCount('domains', 1);
        $this->assertDatabaseHas('domains', ['name' => 'shared.example']);
        $this->assertSame(2, CampaignDomain::query()->count());
    }

    public function test_process_import_skips_a_host_already_used_by_wp_domains(): void
    {
        [$campaignCategory, $campaignGroup] = $this->defaults();
        $user = User::factory()->create();
        WpDomain::factory()->create([
            'name' => 'shared-wp.example',
            'api_url' => 'https://shared-wp.example/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        Queue::fake([CheckCampaignDomainConnection::class]);
        Storage::fake('local');

        $path = 'campaign-imports/'.$user->id.'/1-fixture.xlsx';
        Storage::disk('local')->put($path, file_get_contents($this->spreadsheetPath([
            ['domain', 'api_url', 'api_key', 'category', 'group'],
            ['shared-wp.example', 'https://shared-wp.example/api', 'campaign-key', 'default', 'default'],
            ['campaign-only.example', 'https://campaign-only.example/api', 'campaign-key-two', '', ''],
        ])));

        $import = $user->campaignImports()->create([
            'filename' => 'rows.xlsx',
            'stored_path' => $path,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => CampaignImport::STATUS_IMPORTING,
        ]);

        (new ProcessCampaignDomainImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(CampaignImport::STATUS_SUCCESS, $import->status);
        $this->assertSame(1, $import->rows_imported);
        $this->assertSame(1, $import->rows_skipped);
        $this->assertDatabaseMissing('campaign_domains', ['name' => 'shared-wp.example']);
        $this->assertDatabaseHas('campaign_domains', [
            'name' => 'campaign-only.example',
            'campaign_category_id' => $campaignCategory->id,
            'campaign_group_id' => $campaignGroup->id,
        ]);
        $this->assertDatabaseCount('wp_domains', 1);
    }

    public function test_other_user_cannot_view_or_delete_a_campaign_import(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $import = CampaignImport::factory()->for($owner)->create([
            'filename' => 'owner-import.xlsx',
            'status' => CampaignImport::STATUS_SUCCESS,
        ]);

        $this->actingAs($other)
            ->getJson(route('admin.campaign-domains.imports.show', $import))
            ->assertNotFound();

        $this->actingAs($other)
            ->deleteJson(route('admin.campaign-domains.imports.destroy', $import))
            ->assertNotFound();

        $this->assertDatabaseHas('campaign_imports', ['id' => $import->id]);
    }

    /**
     * @return array{0: CampaignCategory, 1: CampaignGroup}
     */
    private function defaults(): array
    {
        $owner = User::factory()->create(['role' => 'super_admin']);
        $category = CampaignCategory::factory()->for($owner)->create([
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'description' => null,
        ]);
        $group = CampaignGroup::factory()->for($owner)->create([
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
