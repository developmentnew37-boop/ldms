<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CampaignRemoteDeleteUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $campaigns
     */
    public function __construct(
        public ?int $userId,
        public array $campaigns,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        if ($this->userId === null) {
            return [new PrivateChannel('admin.campaigns')];
        }

        return [new PrivateChannel('user.'.$this->userId.'.campaigns')];
    }

    public function broadcastAs(): string
    {
        return 'CampaignRemoteDeleteUpdated';
    }

    /**
     * @return array{campaigns: list<array<string, mixed>>}
     */
    public function broadcastWith(): array
    {
        return [
            'campaigns' => $this->campaigns,
        ];
    }
}
