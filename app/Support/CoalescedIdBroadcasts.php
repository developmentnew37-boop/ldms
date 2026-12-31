<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

abstract class CoalescedIdBroadcasts extends CoalescedBroadcasts
{
    /**
     * @return class-string<Model>
     */
    abstract protected function model(): string;

    protected function pushId(int $id): void
    {
        $this->guarded(null, function () use ($id): void {
            $record = $this->model()::query()->find($id, ['id', 'user_id']);

            if ($record === null) {
                return;
            }

            $this->bufferFor((int) $record->getAttribute('user_id'), function (array $entries) use ($id): array {
                $entries[$id] = $id;

                return $entries;
            });
        });
    }

    /**
     * @return list<int>
     */
    public function pullIds(?int $userId): array
    {
        return array_values(array_map('intval', $this->pullEntries($userId)));
    }
}
