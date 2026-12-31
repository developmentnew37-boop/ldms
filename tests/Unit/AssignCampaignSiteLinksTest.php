<?php

namespace Tests\Unit;

use App\Services\AssignCampaignSiteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssignCampaignSiteLinksTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: int, 2: int, 3: list<int>}>
     */
    public static function lockedExamples(): array
    {
        return [
            'three sites ten links three each' => [3, 10, 3, [4, 3, 3]],
            'four sites leftover remainder' => [4, 187, 25, [50, 50, 50, 37]],
            'twenty sites wrap to fill every site' => [20, 250, 25, array_fill(0, 20, 25)],
            'five sites three links one each wraps' => [5, 3, 1, [1, 1, 1, 1, 1]],
            'two sites three links two each wraps last site' => [2, 3, 2, [2, 2]],
        ];
    }

    #[DataProvider('lockedExamples')]
    public function test_assigns_locked_split_counts(int $sites, int $links, int $linksPerSite, array $expectedCounts): void
    {
        $siteIds = range(1, $sites);
        $linkIds = range(101, 100 + $links);

        $assignments = (new AssignCampaignSiteLinks)->assign($siteIds, $linkIds, $linksPerSite);

        $this->assertSame($expectedCounts, array_map('count', array_values($assignments)));
        $this->assertSame($linkIds, $this->uniqueAssigned($assignments, $linkIds));
    }

    public function test_later_round_gives_only_leftover_links(): void
    {
        $assignments = (new AssignCampaignSiteLinks)->assign([1, 2, 3], [11, 12, 13, 14, 15, 16, 17, 18, 19, 20], 3);

        $this->assertSame([11, 12, 13, 20], $assignments[1]);
        $this->assertSame([14, 15, 16], $assignments[2]);
        $this->assertSame([17, 18, 19], $assignments[3]);
    }

    public function test_exhausted_link_list_restarts_at_the_first_link(): void
    {
        $assignments = (new AssignCampaignSiteLinks)->assign([1, 2, 3, 4, 5], [1, 2, 3], 1);

        $this->assertSame([1], $assignments[1]);
        $this->assertSame([2], $assignments[2]);
        $this->assertSame([3], $assignments[3]);
        $this->assertSame([1], $assignments[4]);
        $this->assertSame([2], $assignments[5]);
    }

    public function test_links_per_site_above_client_count_gives_each_site_the_unique_list_once(): void
    {
        $assignments = (new AssignCampaignSiteLinks)->assign([1, 2], [8, 9, 10], 10);

        $this->assertSame([8, 9, 10], $assignments[1]);
        $this->assertSame([8, 9, 10], $assignments[2]);
    }

    public function test_a_site_never_receives_the_same_client_link_twice(): void
    {
        $assignments = (new AssignCampaignSiteLinks)->assign([1, 2], [1, 2, 3], 2);

        $this->assertSame([1, 2], $assignments[1]);
        $this->assertSame([3, 1], $assignments[2]);
        $this->assertSame($assignments[2], array_values(array_unique($assignments[2])));
    }

    /**
     * @param  array<int, list<int>>  $assignments
     * @param  list<int>  $linkIds
     * @return list<int>
     */
    private function uniqueAssigned(array $assignments, array $linkIds): array
    {
        $seen = [];

        foreach ($assignments as $assigned) {
            foreach ($assigned as $linkId) {
                $seen[$linkId] = true;
            }
        }

        return array_values(array_filter($linkIds, fn (int $linkId): bool => isset($seen[$linkId])));
    }
}
