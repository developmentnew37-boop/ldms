<?php

namespace App\Support;

use App\Models\CampaignImport;

class PresentCampaignDomainImport
{
    /**
     * Compact campaign-domain-import payload for WebSocket clients.
     *
     * @return array<string, mixed>
     */
    public static function from(CampaignImport $import, bool $includeOwner = false): array
    {
        $item = [
            'id' => (int) $import->id,
            'filename' => $import->filename,
            'status' => $import->status,
            'total_rows' => (int) $import->total_rows,
            'rows_imported' => (int) $import->rows_imported,
            'rows_skipped' => (int) $import->rows_skipped,
            'created_at' => $import->created_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $import->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($includeOwner) {
            $import->loadMissing('user:id,name');
            $item['owner'] = $import->user?->name ?? '';
        }

        return $item;
    }
}
