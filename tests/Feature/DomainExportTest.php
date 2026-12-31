<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DomainExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_export_domains(): void
    {
        $this->get(route('admin.domains.export'))
            ->assertRedirect(route('login'));
    }

    public function test_export_downloads_xlsx_without_api_keys(): void
    {
        [$category, $group] = $this->defaults();
        $user = User::factory()->create();
        Domain::factory()->for($user)->create([
            'name' => 'alpha.example.test',
            'api_url' => 'https://alpha.example.test/api/status',
            'api_key' => 'secret-alpha',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => 'Alpha notes',
        ]);
        Domain::factory()->for($user)->create([
            'name' => 'beta.example.test',
            'api_url' => 'https://beta.example.test/api/status',
            'api_key' => 'secret-beta',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
        ]);

        $response = $this->actingAs($user)->get(route('admin.domains.export'));

        $response->assertOk();
        $this->assertStringContainsString(
            'attachment',
            (string) $response->headers->get('content-disposition'),
        );
        $this->assertStringContainsString(
            '.xlsx',
            (string) $response->headers->get('content-disposition'),
        );

        $path = tempnam(sys_get_temp_dir(), 'ldms-export-').'.xlsx';
        file_put_contents($path, $response->streamedContent());

        $sheet = IOFactory::load($path)->getActiveSheet()->toArray(null, true, true, false);
        @unlink($path);

        $this->assertSame(['domain', 'api_url', 'category', 'group', 'notes'], $sheet[0]);
        $this->assertNotContains('api_key', $sheet[0]);

        $rows = collect($sheet)->slice(1)->values();
        $this->assertCount(2, $rows);

        $byDomain = $rows->keyBy(fn (array $row): string => (string) $row[0]);
        $this->assertSame('https://alpha.example.test/api/status', $byDomain['alpha.example.test'][1]);
        $this->assertSame('Default', $byDomain['alpha.example.test'][2]);
        $this->assertSame('Default', $byDomain['alpha.example.test'][3]);
        $this->assertSame('Alpha notes', $byDomain['alpha.example.test'][4]);
        $this->assertSame('', (string) $byDomain['beta.example.test'][4]);

        $flat = collect($sheet)->flatten()->all();
        $this->assertNotContains('secret-alpha', $flat);
        $this->assertNotContains('secret-beta', $flat);
        $this->assertNotContains('default', $flat);
    }

    public function test_editor_export_excludes_other_users_domains(): void
    {
        [$category, $group] = $this->defaults();
        $owner = User::factory()->create(['role' => 'editor']);
        $editor = User::factory()->create(['role' => 'editor']);

        Domain::factory()->for($owner)->create([
            'name' => 'owned.example.test',
            'api_url' => 'https://owned.example.test/api/status',
            'api_key' => 'owned-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
        ]);
        Domain::factory()->for($editor)->create([
            'name' => 'mine.example.test',
            'api_url' => 'https://mine.example.test/api/status',
            'api_key' => 'mine-key',
            'category_id' => $category->id,
            'group_id' => $group->id,
            'notes' => null,
        ]);

        $response = $this->actingAs($editor)->get(route('admin.domains.export'));
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'ldms-export-').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet()->toArray(null, true, true, false);
        @unlink($path);

        $domains = collect($sheet)->slice(1)->pluck(0)->all();
        $this->assertSame(['mine.example.test'], $domains);
    }

    public function test_export_with_no_domains_returns_headers_only(): void
    {
        $this->defaults();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('admin.domains.export'));
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'ldms-export-').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet()->toArray(null, true, true, false);
        @unlink($path);

        $this->assertSame(['domain', 'api_url', 'category', 'group', 'notes'], $sheet[0]);
        $this->assertCount(1, $sheet);
    }

    public function test_domains_index_shows_export_link(): void
    {
        $this->defaults();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.domains.index'))
            ->assertOk()
            ->assertSee('Export')
            ->assertSee(route('admin.domains.export'), false);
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
