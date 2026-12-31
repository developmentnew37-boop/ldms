<?php

namespace App\Services;

class AssignCampaignSiteLinks
{
    /**
     * Assign client links to sites in entered order.
     *
     * Each site is filled up to $linksPerSite, wrapping the link list when it
     * ends. Sites are visited in order. After the last site, assignment stops
     * once every original link has been used at least once. If leftovers remain,
     * assignment restarts at the first site. On that later round, fewer than
     * $linksPerSite leftovers are given as-is.
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $linkIds
     * @return array<int, list<int>>
     */
    public function assign(array $siteIds, array $linkIds, int $linksPerSite): array
    {
        $siteIds = array_values($siteIds);
        $linkIds = array_values($linkIds);
        $assignments = [];

        foreach ($siteIds as $siteId) {
            $assignments[$siteId] = [];
        }

        $siteCount = count($siteIds);
        $linkCount = count($linkIds);

        if ($siteCount === 0 || $linkCount === 0 || $linksPerSite < 1) {
            return $assignments;
        }

        $firstRoundTarget = min($linksPerSite, $linkCount);
        $assignedAnywhere = array_fill_keys($linkIds, false);
        $linkIndex = 0;
        $laterRound = false;

        while (true) {
            foreach ($siteIds as $siteId) {
                $onSite = array_fill_keys($assignments[$siteId], true);

                if ($laterRound) {
                    $unassigned = $this->unassignedLinkIds($linkIds, $assignedAnywhere);

                    if ($unassigned === []) {
                        break 2;
                    }

                    if (count($unassigned) < $linksPerSite) {
                        foreach ($unassigned as $linkId) {
                            if (isset($onSite[$linkId])) {
                                continue;
                            }

                            $assignments[$siteId][] = $linkId;
                            $onSite[$linkId] = true;
                            $assignedAnywhere[$linkId] = true;
                        }

                        continue;
                    }
                }

                $needed = $laterRound
                    ? min($linksPerSite, $linkCount - count($assignments[$siteId]))
                    : $firstRoundTarget - count($assignments[$siteId]);

                $skipped = 0;

                while ($needed > 0) {
                    if (count($onSite) >= $linkCount) {
                        break;
                    }

                    $candidate = $linkIds[$linkIndex];
                    $linkIndex = ($linkIndex + 1) % $linkCount;

                    if (isset($onSite[$candidate])) {
                        $skipped++;

                        if ($skipped >= $linkCount) {
                            break;
                        }

                        continue;
                    }

                    $assignments[$siteId][] = $candidate;
                    $onSite[$candidate] = true;
                    $assignedAnywhere[$candidate] = true;
                    $needed--;
                    $skipped = 0;
                }
            }

            if ($this->unassignedLinkIds($linkIds, $assignedAnywhere) === []) {
                break;
            }

            $laterRound = true;
        }

        return $assignments;
    }

    /**
     * @param  list<int>  $linkIds
     * @param  array<int, bool>  $assignedAnywhere
     * @return list<int>
     */
    private function unassignedLinkIds(array $linkIds, array $assignedAnywhere): array
    {
        $unassigned = [];

        foreach ($linkIds as $linkId) {
            if (! ($assignedAnywhere[$linkId] ?? false)) {
                $unassigned[] = $linkId;
            }
        }

        return $unassigned;
    }
}
