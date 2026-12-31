<?php

namespace App\Support;

use App\Models\Domain;

class PresentDomainConnection
{
    /**
     * @return array<string, mixed>
     */
    public static function from(Domain $domain, bool $includeOwner = false): array
    {
        $item = [
            'id' => (int) $domain->id,
            'name' => $domain->name,
            'notes' => $domain->notes,
            'category_id' => $domain->category_id,
            'category' => $domain->category?->name ?? '',
            'group_id' => $domain->group_id,
            'group' => $domain->group?->name ?? '',
            'last_error' => $domain->last_error !== null && $domain->last_error > 0 ? $domain->last_error : null,
            'last_error_label' => $domain->lastErrorLabel(),
            'check_attempts' => (int) $domain->check_attempts,
            'attempts_total' => $domain->attemptTotal(),
            'check_generation' => (int) $domain->check_generation,
            'next_attempt_at' => $domain->next_attempt_at?->clone()->utc()->toIso8601String(),
            'check_started_at' => $domain->check_started_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $domain->updated_at?->clone()->utc()->toIso8601String(),
            'can_retry' => $domain->canRetry(),
            ...$domain->connectionState(),
        ];

        if ($includeOwner) {
            $item['owner'] = $domain->user?->name ?? '';
        }

        return $item;
    }
}
