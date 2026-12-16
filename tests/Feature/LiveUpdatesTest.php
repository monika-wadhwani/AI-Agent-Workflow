<?php

use App\Broadcasting\WorkspaceChannel;
use App\Enums\RunStatus;
use App\Events\RunUpdated;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->workspace = workspace('Acme');
    actingInWorkspace($this->workspace);
});

function channelUser(?int $workspaceId = null): User
{
    $user = User::create([
        'name' => 'Listener',
        'email' => 'listener'.uniqid().'@example.com',
        'password' => 'a-long-password',
    ]);

    if ($workspaceId !== null) {
        $user->workspaces()->attach($workspaceId, ['role' => 'member']);
    }

    return $user;
}

it('lets a member listen to their own workspace channel', function () {
    $user = channelUser($this->workspace->id);

    expect((new WorkspaceChannel)->join($user, $this->workspace->id))->toBeTrue();
});

it('keeps an outsider off the channel', function () {
    $outsider = channelUser();

    expect((new WorkspaceChannel)->join($outsider, $this->workspace->id))->toBeFalse();
});

it('keeps a member of one workspace off another workspace channel', function () {
    $other = workspace('Other');
    $user = channelUser($other->id);

    expect((new WorkspaceChannel)->join($user, $this->workspace->id))->toBeFalse()
        ->and((new WorkspaceChannel)->join($user, 999999))->toBeFalse();
});

it('announces a run status change on the workspace channel', function () {
    Event::fake([RunUpdated::class]);
    $run = newRun(newAgent());

    $run->transitionTo(RunStatus::Running);

    Event::assertDispatched(RunUpdated::class, fn (RunUpdated $e) => $e->runId === $run->id
        && $e->workspaceId === $this->workspace->id
        && $e->from === 'pending'
        && $e->to === 'running');
});

it('sends only ids and the status over the socket, never private text', function () {
    $run = newRun(newAgent());
    $run->error = 'secret internal error';
    $run->output = 'secret output';

    $event = new RunUpdated($run->id, $run->workspace_id, $run->agent_id, 'running', 'failed');

    expect(array_keys($event->broadcastWith()))->toBe(['run_id', 'agent_id', 'from', 'status'])
        ->and(json_encode($event->broadcastWith()))->not->toContain('secret');
});

it('broadcasts on a private channel that belongs to one workspace', function () {
    $event = new RunUpdated(1, $this->workspace->id, 1, 'pending', 'running');

    $channel = $event->broadcastOn()[0];

    expect($channel)->toBeInstanceOf(PrivateChannel::class)
        ->and($channel->name)->toBe("private-workspace.{$this->workspace->id}")
        ->and($event->broadcastAs())->toBe('run.updated');
});

it('is queued and only sent after the database change is saved', function () {
    expect(RunUpdated::class)
        ->toImplement(ShouldBroadcast::class)
        ->toImplement(ShouldDispatchAfterCommit::class);
});

it('lists the newest runs of the current workspace only', function () {
    $first = newRun(newAgent());
    $second = newRun(newAgent());

    $other = workspace('Other');
    actingInWorkspace($other);
    newRun(newAgent());

    actingInWorkspace($this->workspace);
    actingAsMemberOf($this->workspace);

    $this->getJson('/api/runs')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $second->id)
        ->assertJsonPath('data.1.id', $first->id);
});