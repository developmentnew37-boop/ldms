<?php

namespace App\Services;

use App\Jobs\CheckCampaignDomainConnection;
use App\Jobs\CheckDomainConnection;
use App\Jobs\CheckWpDomainConnection;
use App\Models\CampaignCategory;
use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\Category;
use App\Models\Domain;
use App\Models\Group;
use App\Models\User;
use App\Models\WpCategory;
use App\Models\WpDomain;
use App\Models\WpGroup;
use App\Support\DomainHost;
use App\Support\ReservedHost;
use App\Support\WebhookDomainType;
use App\Support\WpDomainHost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WebhookDomainIntake
{
    /**
     * @param  array{domain: string, domain_type: int, api_key: string, notes?: string|null, category?: string|null, group?: string|null, notes_provided: bool}  $payload
     * @return array{created: bool, hostname: string, domain_type: string, connection_status: string}
     */
    public function handle(User $user, array $payload): array
    {
        $host = DomainHost::normalize($payload['domain']);

        if ($host === null) {
            throw ValidationException::withMessages([
                'domain' => 'Enter a valid domain name.',
            ]);
        }

        $type = (int) $payload['domain_type'];
        $apiKey = trim($payload['api_key']);

        if ($apiKey === '') {
            throw ValidationException::withMessages([
                'api_key' => 'Enter an API key.',
            ]);
        }

        return match ($type) {
            WebhookDomainType::LINK => $this->intakeLink($user, $host, $apiKey, $payload),
            WebhookDomainType::CAMPAIGN => $this->intakeCampaign($user, $host, $apiKey, $payload),
            WebhookDomainType::WP => $this->intakeWp($user, $host, $apiKey, $payload),
            default => throw ValidationException::withMessages([
                'domain_type' => 'Choose a valid domain type.',
            ]),
        };
    }

    /**
     * @param  array{notes?: string|null, category?: string|null, group?: string|null, notes_provided: bool}  $payload
     * @return array{created: bool, hostname: string, domain_type: string, connection_status: string}
     */
    private function intakeLink(User $user, string $host, string $apiKey, array $payload): array
    {
        $apiUrl = DomainHost::statusUrl($host);
        $existing = Domain::query()
            ->where(function (Builder $query) use ($host, $apiUrl): void {
                $query->where('name', $host)->orWhere('api_url', $apiUrl);
            })
            ->first();

        if ($existing instanceof Domain) {
            return $this->updateExisting($user, $existing, $apiKey, $payload, WebhookDomainType::LINK, function (Domain $domain): void {
                CheckDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
            });
        }

        if (ReservedHost::usedByWp($host)) {
            throw ValidationException::withMessages([
                'domain' => ReservedHost::otherWorkspaceMessage(),
            ]);
        }

        $categoryId = $this->resolveAssignment($user, Category::class, $payload['category'] ?? null, 'category');
        $groupId = $this->resolveAssignment($user, Group::class, $payload['group'] ?? null, 'group');
        $notes = $this->notesValue($payload);

        try {
            DB::transaction(function () use ($user, $host, $apiUrl, $apiKey, $categoryId, $groupId, $notes): void {
                $domain = $user->domains()->create([
                    'name' => $host,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'category_id' => $categoryId,
                    'group_id' => $groupId,
                    'notes' => $notes,
                ]);
                Group::query()->whereKey($groupId)->increment('total_domains');
                $domain->forceFill([
                    'check_generation' => (int) $domain->check_generation + 1,
                ])->refreshConnectionStatus()->save();
                CheckDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'domain' => 'A domain with this name already exists.',
            ]);
        }

        return $this->result(true, $host, WebhookDomainType::LINK);
    }

    /**
     * @param  array{notes?: string|null, category?: string|null, group?: string|null, notes_provided: bool}  $payload
     * @return array{created: bool, hostname: string, domain_type: string, connection_status: string}
     */
    private function intakeCampaign(User $user, string $host, string $apiKey, array $payload): array
    {
        $apiUrl = DomainHost::statusUrl($host);
        $existing = CampaignDomain::query()
            ->where(function (Builder $query) use ($host, $apiUrl): void {
                $query->where('name', $host)->orWhere('api_url', $apiUrl);
            })
            ->first();

        if ($existing instanceof CampaignDomain) {
            return $this->updateExisting($user, $existing, $apiKey, $payload, WebhookDomainType::CAMPAIGN, function (CampaignDomain $domain): void {
                CheckCampaignDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
            });
        }

        if (ReservedHost::usedByWp($host)) {
            throw ValidationException::withMessages([
                'domain' => ReservedHost::otherWorkspaceMessage(),
            ]);
        }

        $categoryId = $this->resolveAssignment($user, CampaignCategory::class, $payload['category'] ?? null, 'category');
        $groupId = $this->resolveAssignment($user, CampaignGroup::class, $payload['group'] ?? null, 'group');
        $notes = $this->notesValue($payload);

        try {
            DB::transaction(function () use ($user, $host, $apiUrl, $apiKey, $categoryId, $groupId, $notes): void {
                $domain = $user->campaignDomains()->create([
                    'name' => $host,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'campaign_category_id' => $categoryId,
                    'campaign_group_id' => $groupId,
                    'notes' => $notes,
                ]);
                CampaignGroup::query()->whereKey($groupId)->increment('total_domains');
                $domain->forceFill([
                    'check_generation' => (int) $domain->check_generation + 1,
                ])->refreshConnectionStatus()->save();
                CheckCampaignDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'domain' => 'A domain with this name already exists.',
            ]);
        }

        return $this->result(true, $host, WebhookDomainType::CAMPAIGN);
    }

    /**
     * @param  array{notes?: string|null, category?: string|null, group?: string|null, notes_provided: bool}  $payload
     * @return array{created: bool, hostname: string, domain_type: string, connection_status: string}
     */
    private function intakeWp(User $user, string $host, string $apiKey, array $payload): array
    {
        $apiUrl = WpDomainHost::statusUrl($host);
        $existing = WpDomain::query()
            ->where(function (Builder $query) use ($host, $apiUrl): void {
                $query->where('name', $host)->orWhere('api_url', $apiUrl);
            })
            ->first();

        if ($existing instanceof WpDomain) {
            return $this->updateExisting($user, $existing, $apiKey, $payload, WebhookDomainType::WP, function (WpDomain $domain): void {
                CheckWpDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
            });
        }

        if (ReservedHost::usedByLinkBatchesOrCampaigns($host)) {
            throw ValidationException::withMessages([
                'domain' => ReservedHost::otherWorkspaceMessage(),
            ]);
        }

        $categoryId = $this->resolveAssignment($user, WpCategory::class, $payload['category'] ?? null, 'category');
        $groupId = $this->resolveAssignment($user, WpGroup::class, $payload['group'] ?? null, 'group');
        $notes = $this->notesValue($payload);

        try {
            DB::transaction(function () use ($user, $host, $apiUrl, $apiKey, $categoryId, $groupId, $notes): void {
                $domain = $user->wpDomains()->create([
                    'name' => $host,
                    'api_url' => $apiUrl,
                    'api_key' => $apiKey,
                    'wp_category_id' => $categoryId,
                    'wp_group_id' => $groupId,
                    'notes' => $notes,
                ]);
                WpGroup::query()->whereKey($groupId)->increment('total_domains');
                $domain->forceFill([
                    'check_generation' => (int) $domain->check_generation + 1,
                ])->refreshConnectionStatus()->save();
                CheckWpDomainConnection::dispatch($domain->id, (int) $domain->check_generation)->afterCommit();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'domain' => 'A domain with this name already exists.',
            ]);
        }

        return $this->result(true, $host, WebhookDomainType::WP);
    }

    /**
     * @param  array{notes?: string|null, notes_provided: bool}  $payload
     * @param  callable(Domain|CampaignDomain|WpDomain): void  $dispatch
     * @return array{created: bool, hostname: string, domain_type: string, connection_status: string}
     */
    private function updateExisting(
        User $user,
        Domain|CampaignDomain|WpDomain $domain,
        string $apiKey,
        array $payload,
        int $type,
        callable $dispatch,
    ): array {
        if ((int) $domain->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'domain' => 'A domain with this name already exists.',
            ]);
        }

        DB::transaction(function () use ($domain, $apiKey, $payload, $dispatch): void {
            $attributes = ['api_key' => $apiKey];

            if ($payload['notes_provided']) {
                $attributes['notes'] = $this->notesValue($payload);
            }

            $domain->update($attributes);
            $domain->forceFill([
                'last_error' => null,
                'last_health_error' => null,
                'last_checked_at' => null,
                'check_attempts' => 0,
                'next_attempt_at' => null,
                'check_started_at' => null,
                'check_generation' => (int) $domain->check_generation + 1,
            ])->refreshConnectionStatus()->save();
            $dispatch($domain);
        });

        return $this->result(false, (string) $domain->name, $type);
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function resolveAssignment(User $user, string $model, mixed $value, string $field): int
    {
        $needle = is_string($value) ? trim($value) : '';

        if ($needle === '') {
            $defaultId = $model::query()->where('is_default', true)->value('id');

            if ($defaultId === null) {
                throw ValidationException::withMessages([
                    $field => 'Default '.$field.' is not available.',
                ]);
            }

            return (int) $defaultId;
        }

        $query = $model::query();

        if (! $this->managesEveryDomain($user)) {
            $query->where(function (Builder $builder) use ($user): void {
                $builder->where('is_default', true)
                    ->orWhere('user_id', $user->id);
            });
        }

        $bySlug = (clone $query)->where('slug', $needle)->first();

        if ($bySlug instanceof Model) {
            return (int) $bySlug->getKey();
        }

        $matches = (clone $query)
            ->whereRaw('lower(name) = ?', [mb_strtolower($needle)])
            ->get();

        if ($matches->count() !== 1) {
            throw ValidationException::withMessages([
                $field => 'Choose a '.$field.' you can use.',
            ]);
        }

        return (int) $matches->first()->getKey();
    }

    /**
     * @param  array{notes?: string|null}  $payload
     */
    private function notesValue(array $payload): ?string
    {
        $notes = trim((string) ($payload['notes'] ?? ''));

        return $notes === '' ? null : $notes;
    }

    /**
     * @return array{created: bool, hostname: string, domain_type: string, connection_status: string}
     */
    private function result(bool $created, string $hostname, int $type): array
    {
        return [
            'created' => $created,
            'hostname' => $hostname,
            'domain_type' => WebhookDomainType::label($type),
            'connection_status' => 'checking',
        ];
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }
}
