<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Entries are ['removed' => bool, 'domains' => array<int, int>] keyed by record id.
 */
abstract class CoalescedDeletionBroadcasts extends CoalescedBroadcasts
{
    /**
     * @return class-string<Model>
     */
    abstract protected function model(): string;

    protected function pushLiving(int $id, ?int $domainId): void
    {
        $this->guarded(null, function () use ($id, $domainId): void {
            $record = $this->model()::query()->find($id, ['id', 'user_id']);

            if ($record === null) {
                return;
            }

            $this->bufferFor((int) $record->getAttribute('user_id'), function (array $entries) use ($id, $domainId): array {
                $domains = $entries[$id]['domains'] ?? [];

                if ($domainId !== null) {
                    $domains[$domainId] = $domainId;
                }

                $entries[$id] = ['removed' => false, 'domains' => $domains];

                return $entries;
            });
        });
    }

    protected function pushRemovedId(int $id, int $userId): void
    {
        $this->bufferFor($userId, function (array $entries) use ($id): array {
            $entries[$id] = ['removed' => true, 'domains' => []];

            return $entries;
        });
    }

    /**
     * @return array{living: list<int>, removed: list<int>, dirtyDomains: array<int, list<int>>}
     */
    public function pull(?int $userId): array
    {
        return self::unpack($this->pullEntries($userId));
    }

    /**
     * @param  array<int, array{removed: bool, domains: array<int, int>}>  $entries
     * @return array{living: list<int>, removed: list<int>, dirtyDomains: array<int, list<int>>}
     */
    public static function unpack(array $entries): array
    {
        $buffers = ['living' => [], 'removed' => [], 'dirtyDomains' => []];

        foreach ($entries as $id => $entry) {
            $buffers[$entry['removed'] ? 'removed' : 'living'][] = (int) $id;

            if ($entry['domains'] !== []) {
                $buffers['dirtyDomains'][(int) $id] = array_values($entry['domains']);
            }
        }

        return $buffers;
    }

    protected function mergeRecovered(mixed $older, mixed $newer): mixed
    {
        if ($older['removed'] || $newer['removed']) {
            return ['removed' => true, 'domains' => []];
        }

        return ['removed' => false, 'domains' => $older['domains'] + $newer['domains']];
    }

    protected function remainingAfterSent(mixed $entry, array $piece): mixed
    {
        foreach ($piece['remote_delete']['domains'] ?? [] as $domain) {
            unset($entry['domains'][(int) $domain['id']]);
        }

        return $entry;
    }
}
