<?php

namespace Tests\Feature;

use App\Jobs\CheckDomainConnection;
use App\Jobs\ProcessDomainImport;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\Import;
use App\Models\User;
use App\Models\WpDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DomainImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_upload_import(): void
    {
        $this->post(route('admin.domains.import'), [
            'file' => UploadedFile::fake()->create('domains.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ])->assertRedirect(route('login'));
    }

    public function test_upload_queues_import_and_keeps_file(): void
    {
        $this->defaults();
        $user = User::factory()->create();
        Queue::fake();
        Storage::fake('local');

        $response = $this->actingAs($user)->post(route('admin.domains.import'), [
            'file' => $this->uploadedFixture(),
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Import queued.')
            ->assertJsonPath('import.status', Import::STATUS_IMPORTING)
            ->assertJsonPath('import.filename', 'domains-import.xlsx');

        $import = Import::query()->firstOrFail();
        $this->assertNotNull($import->stored_path);
        Storage::disk('local')->assertExists($import->stored_path);
        Queue::assertPushed(ProcessDomainImport::class, fn (ProcessDomainImport $job): bool => $job->importId === $import->id && $job->queue === 'domain-imports');
    }

    public function test_missing_required_header_returns_422(): void
    {
        $this->defaults();
        $user = User::factory()->create();
        Queue::fake();

        $this->actingAs($user)->post(route('admin.domains.import'), [
            'file' => $this->uploadedSpreadsheet([
                ['domain', 'api_key'],
                ['alpha.example', 'test-key'],
            ], 'missing-header.xlsx'),
        ], [
            'Accept' => 'application/json',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The Excel file must include domain, api_url, and api_key columns.');

        $this->assertDatabaseCount('imports', 0);
        Queue::assertNothingPushed();
    }

    public function test_process_import_creates_updates_and_skips_rows(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $news = Category::factory()->for($user)->create([
            'name' => 'News',
            'slug' => 'news',
            'is_default' => false,
        ]);
        $owned = Domain::factory()->for($user)->create([
            'name' => 'owned.example',
            'api_url' => 'https://owned.example/api/status',
            'api_key' => 'old-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'check_generation' => 1,
        ]);
        $foreign = Domain::factory()->for($other)->create([
            'name' => 'foreign.example',
            'api_url' => 'https://foreign.example/api/status',
            'api_key' => 'foreign-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
        ]);
        Queue::fake([CheckDomainConnection::class]);
        Storage::fake('local');

        $path = 'imports/'.$user->id.'/1-fixture.xlsx';
        Storage::disk('local')->put($path, file_get_contents($this->spreadsheetPath([
            ['domain', 'api_url', 'api_key', 'category', 'group'],
            ['alpha.example', 'https://alpha.example/api', 'test-key-alpha', 'unknown-slug', ''],
            ['owned.example', 'https://owned.example/api', 'new-key', 'news', 'default'],
            ['foreign.example', 'https://foreign.example/api', 'hijack-key', 'default', 'default'],
            ['bad.local', 'https://bad.local/api', 'test-key-bad', 'default', 'default'],
            ['', '', '', '', ''],
            ['gamma.example', 'https://gamma.example/api', '', 'default', 'default'],
        ])));

        $import = $user->imports()->create([
            'filename' => 'rows.xlsx',
            'stored_path' => $path,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => Import::STATUS_IMPORTING,
        ]);

        (new ProcessDomainImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(Import::STATUS_SUCCESS, $import->status);
        $this->assertSame(5, $import->total_rows);
        $this->assertSame(2, $import->rows_imported);
        $this->assertSame(3, $import->rows_skipped);
        Storage::disk('local')->assertExists($path);

        $created = Domain::query()->where('name', 'alpha.example')->firstOrFail();
        $this->assertSame('https://alpha.example/api/status', $created->api_url);
        $this->assertSame('test-key-alpha', $created->api_key);
        $this->assertSame($category->id, $created->category_id);
        $this->assertSame($group->id, $created->group_id);
        $this->assertSame($user->id, $created->user_id);

        $owned->refresh();
        $this->assertSame('new-key', $owned->api_key);
        $this->assertSame($news->id, $owned->category_id);
        $this->assertSame(2, $owned->check_generation);

        $foreign->refresh();
        $this->assertSame('foreign-key', $foreign->api_key);

        Queue::assertPushed(CheckDomainConnection::class, 2);
        $this->assertSame(1, $group->refresh()->total_domains);
    }

    public function test_process_import_skips_a_host_already_used_by_wp_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        WpDomain::factory()->create([
            'name' => 'shared-wp.example',
            'api_url' => 'https://shared-wp.example/wp-json/pbn-hidden-link-manager/v1/status',
        ]);
        Queue::fake([CheckDomainConnection::class]);
        Storage::fake('local');

        $path = 'imports/'.$user->id.'/1-fixture.xlsx';
        Storage::disk('local')->put($path, file_get_contents($this->spreadsheetPath([
            ['domain', 'api_url', 'api_key', 'category', 'group'],
            ['shared-wp.example', 'https://shared-wp.example/api', 'batch-key', 'default', 'default'],
            ['batch-only.example', 'https://batch-only.example/api', 'batch-key-two', '', ''],
        ])));

        $import = $user->imports()->create([
            'filename' => 'rows.xlsx',
            'stored_path' => $path,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => Import::STATUS_IMPORTING,
        ]);

        (new ProcessDomainImport($import->id))->handle();

        $import->refresh();
        $this->assertSame(Import::STATUS_SUCCESS, $import->status);
        $this->assertSame(1, $import->rows_imported);
        $this->assertSame(1, $import->rows_skipped);
        $this->assertDatabaseMissing('domains', ['name' => 'shared-wp.example']);
        $this->assertDatabaseHas('domains', [
            'name' => 'batch-only.example',
            'category_id' => $category->id,
            'group_id' => $group->id,
        ]);
        $this->assertDatabaseCount('wp_domains', 1);
    }

    public function test_existing_domain_without_key_change_does_not_recheck(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        $domain = Domain::factory()->for($user)->create([
            'name' => 'stable.example',
            'api_url' => 'https://stable.example/api/status',
            'api_key' => 'same-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
            'check_generation' => 3,
        ]);
        Queue::fake([CheckDomainConnection::class]);
        Storage::fake('local');

        $path = 'imports/'.$user->id.'/stable.xlsx';
        Storage::disk('local')->put($path, file_get_contents($this->spreadsheetPath([
            ['domain', 'api_url', 'api_key', 'category', 'group'],
            ['stable.example', 'https://stable.example/api', 'same-key', 'default', 'default'],
        ])));

        $import = $user->imports()->create([
            'filename' => 'stable.xlsx',
            'stored_path' => $path,
            'status' => Import::STATUS_IMPORTING,
        ]);

        (new ProcessDomainImport($import->id))->handle();

        $domain->refresh();
        $this->assertSame(3, $domain->check_generation);
        Queue::assertNothingPushed();
        $this->assertSame(Import::STATUS_SUCCESS, $import->refresh()->status);
        $this->assertSame(1, $import->rows_imported);
    }

    public function test_editor_lists_only_own_imports_and_admin_sees_owner(): void
    {
        $this->defaults();
        $editor = User::factory()->create(['role' => 'editor', 'name' => 'Eve Editor']);
        $other = User::factory()->create(['role' => 'editor', 'name' => 'Other Editor']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin']);

        $own = $editor->imports()->create([
            'filename' => 'mine.xlsx',
            'status' => Import::STATUS_SUCCESS,
            'total_rows' => 1,
            'rows_imported' => 1,
            'rows_skipped' => 0,
        ]);
        $other->imports()->create([
            'filename' => 'theirs.xlsx',
            'status' => Import::STATUS_SUCCESS,
            'total_rows' => 1,
            'rows_imported' => 1,
            'rows_skipped' => 0,
        ]);

        $this->actingAs($editor)->getJson(route('admin.domains.imports.index'))
            ->assertOk()
            ->assertJsonCount(1, 'imports')
            ->assertJsonPath('imports.0.id', $own->id)
            ->assertJsonMissingPath('imports.0.owner');

        $this->actingAs($admin)->getJson(route('admin.domains.imports.index'))
            ->assertOk()
            ->assertJsonCount(2, 'imports')
            ->assertJsonFragment(['owner' => 'Eve Editor'])
            ->assertJsonFragment(['owner' => 'Other Editor']);
    }

    public function test_delete_removes_file_and_import_but_keeps_domains(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        Storage::fake('local');

        $domain = Domain::factory()->for($user)->create([
            'name' => 'keep.example',
            'api_url' => 'https://keep.example/api/status',
            'api_key' => 'keep-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
        ]);

        $path = 'imports/'.$user->id.'/delete-me.xlsx';
        Storage::disk('local')->put($path, 'fake-xlsx');
        $import = $user->imports()->create([
            'filename' => 'delete-me.xlsx',
            'stored_path' => $path,
            'status' => Import::STATUS_SUCCESS,
            'total_rows' => 1,
            'rows_imported' => 1,
            'rows_skipped' => 0,
        ]);

        $this->actingAs($user)->deleteJson(route('admin.domains.imports.destroy', $import))
            ->assertOk()
            ->assertJsonPath('message', 'Import deleted.');

        $this->assertDatabaseMissing('imports', ['id' => $import->id]);
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseHas('domains', ['id' => $domain->id, 'name' => 'keep.example']);
    }

    public function test_editor_cannot_delete_another_users_import(): void
    {
        $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);
        $import = $owner->imports()->create([
            'filename' => 'secret.xlsx',
            'status' => Import::STATUS_SUCCESS,
            'total_rows' => 0,
            'rows_imported' => 0,
            'rows_skipped' => 0,
        ]);

        $this->actingAs($editor)->deleteJson(route('admin.domains.imports.destroy', $import))
            ->assertNotFound();

        $this->assertDatabaseHas('imports', ['id' => $import->id]);
    }

    public function test_domains_page_includes_imports_payload(): void
    {
        $this->defaults();
        $user = User::factory()->create();
        $user->imports()->create([
            'filename' => 'page.xlsx',
            'status' => Import::STATUS_IMPORTING,
        ]);

        $this->actingAs($user)->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('data-imports=', false)
            ->assertSee('page.xlsx')
            ->assertSee('Import');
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

    private function uploadedFixture(): UploadedFile
    {
        $path = base_path('tests/Fixtures/domains-import.xlsx');

        return new UploadedFile($path, 'domains-import.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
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
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'ldms-xlsx-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }
}
