<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WpBatchRemoteDeleteUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $batches
     */
    public function __construct(
        public ?int $userId,
        public array $batches,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        if ($this->userId === null) {
            return [new PrivateChannel('admin.wp-batches')];
        }

        return [new PrivateChannel('user.'.$this->userId.'.wp-batches')];
    }

    public function broadcastAs(): string
    {
        return 'WpBatchRemoteDeleteUpdated';
    }

    /**
     * @return array{batches: list<array<string, mixed>>}
     */
    public function broadcastWith(): array
    {
        return [
            'batches' => $this->batches,
        ];
    }
}
