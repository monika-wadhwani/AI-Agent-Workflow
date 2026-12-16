<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A tiny "something changed" ping sent to a workspace's private channel.
 *
 * It carries plain ids and strings, never models: a queued broadcast would reload a model
 * on a worker that has no workspace set, and the tenant guard would hide it.
 * It also carries no input, output or error text: clients fetch details through the
 * authenticated API, so nothing private ever travels over the socket.
 */
class RunUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $runId,
        public readonly int $workspaceId,
        public readonly int $agentId,
        public readonly string $from,
        public readonly string $to,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("workspace.{$this->workspaceId}")];
    }

    public function broadcastAs(): string
    {
        return 'run.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'run_id' => $this->runId,
            'agent_id' => $this->agentId,
            'from' => $this->from,
            'status' => $this->to,
        ];
    }
}