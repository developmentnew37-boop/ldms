<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WpDomainImportsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $imports
     */
    public function __construct(
        public ?int $userId,
        public array $imports,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        if ($this->userId === null) {
            return [new PrivateChannel('admin.wp-domains')];
        }

        return [new PrivateChannel('user.'.$this->userId.'.wp-domains')];
    }

    public function broadcastAs(): string
    {
        return 'WpDomainImportsUpdated';
    }

    /**
     * @return array{imports: list<array<string, mixed>>}
     */
    public function broadcastWith(): array
    {
        return [
            'imports' => $this->imports,
        ];
    }
}
