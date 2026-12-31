<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Counts rows that have a hard-failed chunk: a numeric key present in
 * failed_links_chunks_data and absent from chunk_results.
 */
class HardFailedChunks
{
    public static function countRows(Builder $query): int
    {
        $failedKeys = self::keys('failed_links_chunks_data');
        $resultKeys = self::keys('chunk_results');

        return $query
            ->whereNotNull('completed_at')
            ->where('failed_links', '>', 0)
            ->whereRaw("exists (select 1 from ({$failedKeys}) failed(chunk) where failed.chunk ~ '^[0-9]+$' and failed.chunk not in ({$resultKeys}))")
            ->count();
    }

    private static function keys(string $column): string
    {
        return "select jsonb_object_keys(case when jsonb_typeof({$column}) = 'object' then {$column} else '{}'::jsonb end)"
            ." union all select (generate_series(0, case when jsonb_typeof({$column}) = 'array' then jsonb_array_length({$column}) else 0 end - 1))::text";
    }
}
