<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Models\WpImport;
use App\Support\CoalesceWpDomainImportUpdates;
use App\Support\DomainHost;
use App\Support\ReservedHost;
use App\Support\WpDomainHost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class ProcessWpDomainImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $importId)
    {
        $this->onQueue('wp-imports');
    }

    public function handle(): void
    {
        $import = WpImport::query()->find($this->importId);

        if ($import === null) {
            return;
        }

        $user = User::query()->find($import->user_id);

        if ($user === null || $import->stored_path === null || ! Storage::disk('local')->exists($import->stored_path)) {
            $this->failImport($import);

            return;
        }

        try {
            $sheets = Excel::toCollection($this->reader(), $import->stored_path, 'local');
        } catch (Throwable) {
            $this->failImport($import);

            return;
        }

        /** @var Collection<int, Collection<string, mixed>> $rows */
        $rows = $sheets->first() ?? collect();
        $headers = array_map('strtolower', array_keys($rows->first()?->toArray() ?? []));

        if (! $this->hasRequiredHeaders($headers) || $rows->isEmpty()) {
            $this->failImport($import);

            return;
        }

        $dataRows = $rows->filter(fn (Collection $row): bool => ! $this->rowIsBlank($row))->values();

        if ($dataRows->isEmpty()) {
            $this->failImport($import);

            return;
        }

        $import->forceFill([
            'total_rows' => $dataRows->count(),
            'rows_imported' => 0,
            'rows_skipped' => 0,
            'status' => WpImport::STATUS_IMPORTING,
        ])->save();

        $this->notifyImport();

        $defaultCategoryId = $this->defaultCategoryId();
        $defaultGroupId = $this->defaultGroupId();

        if ($defaultCategoryId === null || $defaultGroupId === null) {
            $this->failImport($import);

            return;
        }

        foreach ($dataRows as $row) {
            $import = WpImport::query()->find($this->importId);

            if ($import === null) {
                return;
            }

            if ($this->importRow($user, $row, $defaultCategoryId, $defaultGroupId)) {
                $import->increment('rows_imported');
            } else {
                $import->increment('rows_skipped');
            }

            $this->notifyImport();
        }

        $import = WpImport::query()->find($this->importId);

        if ($import === null) {
            return;
        }

        $import->forceFill([
            'status' => WpImport::STATUS_SUCCESS,
        ])->save();

        $this->notifyImport();
    }

    public function failed(?Throwable $exception): void
    {
        $import = WpImport::query()->find($this->importId);

        if ($import === null || $import->status !== WpImport::STATUS_IMPORTING) {
            return;
        }

        $this->failImport($import);
    }

    /**
     * @param  Collection<string, mixed>  $row
     */
    private function importRow(User $user, Collection $row, int $defaultCategoryId, int $defaultGroupId): bool
    {
        $domainValue = trim((string) ($row->get('domain') ?? ''));
        $apiUrlValue = trim((string) ($row->get('api_url') ?? ''));
        $apiKey = trim((string) ($row->get('api_key') ?? ''));
        $categorySlug = trim((string) ($row->get('category') ?? ''));
        $groupSlug = trim((string) ($row->get('group') ?? ''));

        if ($domainValue === '' || $apiUrlValue === '' || $apiKey === '' || strlen($apiKey) > 1000) {
            return false;
        }

        $host = DomainHost::normalize($domainValue);

        if ($host === null) {
            return false;
        }

        if (ReservedHost::usedByLinkBatchesOrCampaigns($host)) {
            return false;
        }

        $apiUrl = WpDomainHost::statusUrl($host);
        $categoryId = $this->resolveAssignmentId(WpCategory::class, $user, $categorySlug, $defaultCategoryId);
        $groupId = $this->resolveAssignmentId(WpGroup::class, $user, $groupSlug, $defaultGroupId);

        try {
            return DB::transaction(function () use ($user, $host, $apiUrl, $apiKey, $categoryId, $groupId): bool {
                $existing = WpDomain::query()->where('name', $host)->first();

                if ($existing !== null) {
                    if (! $this->canEditDomain($user, $existing)) {
                        return false;
                    }

                    $oldGroupId = (int) $existing->wp_group_id;
                    $keyChanged = $existing->api_key !== $apiKey;

                    $existing->forceFill([
                        'api_key' => $apiKey,
                        'wp_category_id' => $categoryId,
                        'wp_group_id' => $groupId,
                        'api_url' => $apiUrl,
                    ])->save();

                    if ($oldGroupId !== $groupId) {
                        WpGroup::query()->whereKey($oldGroupId)->where('total_domains', '>', 0)->decrement('total_domains');
                        WpGroup::query()->whereKey($groupId)->increment('total_domains');
                    }

                    if ($keyChanged) {
                        $existing->forceFill([
                            'last_error' => null,
                            'last_health_error' => null,
                            'last_checked_at' => null,
                            'check_attempts' => 0,
                            'next_attempt_at' => null,
                            'check_started_at' => null,
                            'check_generation' => (int) $existing->check_generation + 1,
                        ])->refreshConnectionStatus()->save();
                        CheckWpDomainConnection::dispatch($existing->id, (int) $existing->check_generation)->afterCommit();
                    }

                    return true;
                }

                $domain = $user->wpDomains()->create([
                    'name' => $host,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'wp_category_id' => $categoryId,
                    'wp_group_id' => $groupId,
                    'notes' => null,
                ]);

                WpGroup::query()->whereKey($groupId)->increment('total_domains');
                $domain->forceFill([
                    'check_generation' => (int) $domain->check_generation + 1,
                ])->save();
                CheckWpDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();

                return true;
            });
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function resolveAssignmentId(string $model, User $user, string $slug, int $defaultId): int
    {
        if ($slug === '') {
            return $defaultId;
        }

        $query = $model::query()->where('slug', $slug);

        if (! $this->managesEveryDomain($user)) {
            $query->where(function (Builder $query) use ($user): void {
                $query->where('is_default', true)
                    ->orWhere('user_id', $user->id);
            });
        }

        $id = $query->value('id');

        return $id !== null ? (int) $id : $defaultId;
    }

    private function canEditDomain(User $user, WpDomain $domain): bool
    {
        return $this->managesEveryDomain($user) || (int) $domain->user_id === (int) $user->id;
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }

    private function defaultCategoryId(): ?int
    {
        $id = WpCategory::query()->where('is_default', true)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function defaultGroupId(): ?int
    {
        $id = WpGroup::query()->where('is_default', true)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * @param  list<string>  $headers
     */
    private function hasRequiredHeaders(array $headers): bool
    {
        $normalized = array_map(fn (string $header): string => str_replace(' ', '_', strtolower(trim($header))), $headers);

        return in_array('domain', $normalized, true)
            && in_array('api_url', $normalized, true)
            && in_array('api_key', $normalized, true);
    }

    /**
     * @param  Collection<string, mixed>  $row
     */
    private function rowIsBlank(Collection $row): bool
    {
        return $row->every(fn (mixed $value): bool => trim((string) $value) === '');
    }

    private function reader(): object
    {
        return new class implements ToCollection, WithHeadingRow
        {
            public function collection(Collection $collection): void {}
        };
    }

    private function failImport(?WpImport $import): void
    {
        if ($import === null) {
            return;
        }

        $import->forceFill([
            'status' => WpImport::STATUS_FAILED,
        ])->save();

        $this->notifyImport();
    }

    private function notifyImport(): void
    {
        app(CoalesceWpDomainImportUpdates::class)->push($this->importId);
    }
}
