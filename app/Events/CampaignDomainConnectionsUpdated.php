<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CampaignDomainConnectionsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $domains
     */
    public function __construct(
        public ?int $userId,
        public array $domains,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        if ($this->userId === null) {
            return [new PrivateChannel('admin.campaign-domains')];
        }

        return [new PrivateChannel('user.'.$this->userId.'.campaign-domains')];
    }

    public function broadcastAs(): string
    {
        return 'CampaignDomainConnectionsUpdated';
    }

    /**
     * @return array{domains: list<array<string, mixed>>}
     */
    public function broadcastWith(): array
    {
        return [
            'domains' => $this->domains,
        ];
    }
}
