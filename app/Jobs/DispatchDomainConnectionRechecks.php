<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\DomainListQuery;
use App\Services\QueueDomainConnectionCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fan-out connection rechecks for all domains matching a list-filter snapshot.
 *
 * @phpstan-type RecheckFilters array{q: string, connection: string, category_id: int|null, group_id: int|null}
 */
class DispatchDomainConnectionRechecks implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /**
     * @param  RecheckFilters  $filters
     */
    public function __construct(public int $userId, public array $filters)
    {
        $this->onQueue('domain-connections');
    }

    public function handle(DomainListQuery $listQuery, QueueDomainConnectionCheck $queueCheck): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $listQuery->matching($user, $this->filters)
            ->orderBy('id')
            ->chunkById(100, function ($domains) use ($queueCheck): void {
                foreach ($domains as $domain) {
                    $queueCheck->handle($domain);
                }
            });
    }
}
