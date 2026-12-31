<?php

namespace App\Exports;

use App\Models\WpDomain;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Spreadsheet of WP domains for reporting (no API keys).
 *
 * @implements WithMapping<WpDomain>
 */
class WpDomainsExport implements FromQuery, WithHeadings, WithMapping
{
    /**
     * @param  Builder<WpDomain>  $query
     */
    public function __construct(private Builder $query) {}

    /**
     * @return Builder<WpDomain>
     */
    public function query(): Builder
    {
        return $this->query;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'domain',
            'api_url',
            'category',
            'group',
            'notes',
        ];
    }

    /**
     * @param  WpDomain  $row
     * @return list<string>
     */
    public function map(mixed $row): array
    {
        return [
            (string) $row->name,
            (string) $row->api_url,
            (string) ($row->category?->name ?? ''),
            (string) ($row->group?->name ?? ''),
            (string) ($row->notes ?? ''),
        ];
    }
}
