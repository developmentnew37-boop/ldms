<?php

namespace App\Exports;

use App\Models\CampaignDomain;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Spreadsheet of campaign domains for reporting (no API keys).
 *
 * @implements WithMapping<CampaignDomain>
 */
class CampaignDomainsExport implements FromQuery, WithHeadings, WithMapping
{
    /**
     * @param  Builder<CampaignDomain>  $query
     */
    public function __construct(private Builder $query) {}

    /**
     * @return Builder<CampaignDomain>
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
     * @param  CampaignDomain  $row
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
