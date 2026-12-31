<?php

namespace App\Support;

use App\Models\WpDomain;

class PresentWpDomainConnection
{
    /**
     * @return array<string, mixed>
     */
    public static function from(WpDomain $domain, bool $includeOwner = false): array
    {
        $item = [
            'id' => (int) $domain->id,
            'name' => $domain->name,
            'notes' => $domain->notes,
            'category_id' => $domain->wp_category_id,
            'category' => $domain->category?->name ?? '',
            'group_id' => $domain->wp_group_id,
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
            'show_hidden_links' => $domain->show_hidden_links,
            'visibility_error' => $domain->visibility_error,
            'visibility_checked_at' => $domain->visibility_checked_at?->clone()->utc()->toIso8601String(),
            'block_inspect' => $domain->block_inspect,
            'inspect_error' => $domain->inspect_error,
            'inspect_checked_at' => $domain->inspect_checked_at?->clone()->utc()->toIso8601String(),
            'bots_only' => $domain->bots_only,
            'bots_only_error' => $domain->bots_only_error,
            'bots_only_checked_at' => $domain->bots_only_checked_at?->clone()->utc()->toIso8601String(),
            ...$domain->connectionState(),
        ];

        if ($includeOwner) {
            $item['owner'] = $domain->user?->name ?? '';
        }

        return $item;
    }
}
