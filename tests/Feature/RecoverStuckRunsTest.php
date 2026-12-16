<?php

use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Jobs\ExecuteRun;
use App\Jobs\ResumeRun;
use App\Models\Run;
use App\Support\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeTool;

beforeEach(function () {
    $this->workspace = workspace('Acme');
    actingInWorkspace($this->workspace);
});

it('queues the resume job again when an approved step was never picked up', function () {
    Queue::fake();
    $step = pausedStep(new FakeTool('risky', needsApproval: true));
    runner()->recordDecision($step, true, $step->inputHash());

    $this->travel(11)->minutes();

    $this->artisan('agents:recover-stuck-runs')
        ->expectsOutput('Re-queued 1 run(s), failed 0 stalled run(s).')
        ->assertSuccessful();

    Queue::assertPushed(ResumeRun::class, fn (ResumeRun $job) => $job->runId === $step->run_id);
});

it('queues a run again when no worker ever started it', function () {
    Queue::fake();
    $run = newRun(newAgent());

    $this->travel(11)->minutes();

    $this->artisan('agents:recover-stuck-runs')
        ->expectsOutput('Re-queued 1 run(s), failed 0 stalled run(s).')
        ->assertSuccessful();

    Queue::assertPushed(ExecuteRun::class, fn (ExecuteRun $job) => $job->runId === $run->id);
});

it('fails a run that has said "running" for too long', function () {
    $run = newRun(newAgent());
    $run->transitionTo(RunStatus::Running);

    $this->travel(11)->minutes();

    $this->artisan('agents:recover-stuck-runs')
        ->expectsOutput('Re-queued 0 run(s), failed 1 stalled run(s).')
        ->assertSuccessful();

    $run->refresh();
    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error)->toContain('stalled');
});

it('leaves recent work alone', function () {
    Queue::fake([ExecuteRun::class, ResumeRun::class]);
    $pending = newRun(newAgent());
    $running = newRun(newAgent());
    $running->transitionTo(RunStatus::Running);
    $step = pausedStep(new FakeTool('risky', needsApproval: true));
    runner()->recordDecision($step, true, $step->inputHash());

    $this->travel(2)->minutes();

    $this->artisan('agents:recover-stuck-runs')
        ->expectsOutput('Re-queued 0 run(s), failed 0 stalled run(s).')
        ->assertSuccessful();

    Queue::assertNothingPushed();
    expect($running->refresh()->status)->toBe(RunStatus::Running);
});

it('does not queue the same job again on every minute', function () {
    Queue::fake();
    $step = pausedStep(new FakeTool('risky', needsApproval: true));
    runner()->recordDecision($step, true, $step->inputHash());

    $this->travel(11)->minutes();
    $this->artisan('agents:recover-stuck-runs');
    $this->travel(1)->minutes();
    $this->artisan('agents:recover-stuck-runs');

    Queue::assertPushed(ResumeRun::class, 1);
});

it('ignores a step that is still waiting for a human', function () {
    Queue::fake([ExecuteRun::class, ResumeRun::class]);
    $step = pausedStep(new FakeTool('risky', needsApproval: true));

    $this->travel(11)->minutes();

    $this->artisan('agents:recover-stuck-runs')
        ->expectsOutput('Re-queued 0 run(s), failed 0 stalled run(s).')
        ->assertSuccessful();

    Queue::assertNothingPushed();
    expect($step->refresh()->status)->toBe(StepStatus::WaitingApproval);
});

it('recovers stalled runs in every workspace even though the scheduler has none', function () {
    $runAcme = newRun(newAgent());
    $runAcme->transitionTo(RunStatus::Running);

    $beta = workspace('Beta');
    actingInWorkspace($beta);
    $runBeta = newRun(newAgent());
    $runBeta->transitionTo(RunStatus::Running);

    $this->travel(11)->minutes();
    app(CurrentWorkspace::class)->set(null);

    $this->artisan('agents:recover-stuck-runs')
        ->expectsOutput('Re-queued 0 run(s), failed 2 stalled run(s).')
        ->assertSuccessful();

    actingInWorkspace($this->workspace);
    expect(Run::find($runAcme->id)->status)->toBe(RunStatus::Failed);

    actingInWorkspace($beta);
    expect(Run::find($runBeta->id)->status)->toBe(RunStatus::Failed);
});

it('gets a lost approval all the way to a finished run', function () {
    config(['queue.default' => 'sync']); // the re-queued job runs right away
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    runner()->recordDecision($step, true, $step->inputHash()); // the job was "lost" here

    $this->travel(11)->minutes();
    $this->artisan('agents:recover-stuck-runs')->assertSuccessful();

    expect($tool->executions)->toBe(1)
        ->and(Run::find($step->run_id)->status)->toBe(RunStatus::Completed);
});