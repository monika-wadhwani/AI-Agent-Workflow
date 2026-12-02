<?php

use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\ResumeRun;
use App\Models\Run;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeTool;

beforeEach(function () {
    $this->workspace = workspace('Acme');
    actingInWorkspace($this->workspace);
});

it('writes down an approval without running the tool yet', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);

    runner()->recordDecision($step, true, $step->inputHash());

    expect($tool->executions)->toBe(0)
        ->and($step->refresh()->status)->toBe(StepStatus::Approved)
        ->and(Run::find($step->run_id)->status)->toBe(RunStatus::WaitingApproval);
});

it('runs the approved tool and finishes the run when resumed', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    runner()->recordDecision($step, true, $step->inputHash());

    $run = runner()->resume(Run::find($step->run_id));

    expect($tool->executions)->toBe(1)
        ->and($run->status)->toBe(RunStatus::Completed)
        ->and($run->output)->toBe('Done.')
        ->and($step->refresh()->status)->toBe(StepStatus::Completed);
});

it('carries on without running the tool after a rejection', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    runner()->recordDecision($step, false);

    $run = runner()->resume(Run::find($step->run_id));

    expect($tool->executions)->toBe(0)
        ->and($step->refresh()->status)->toBe(StepStatus::Rejected)
        ->and($run->status)->toBe(RunStatus::Completed);
});

it('does nothing while a human has not answered yet', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);

    runner()->resume(Run::find($step->run_id));

    expect($tool->executions)->toBe(0)
        ->and($step->refresh()->status)->toBe(StepStatus::WaitingApproval)
        ->and(Run::find($step->run_id)->status)->toBe(RunStatus::WaitingApproval);
});

it('runs the tool only once even if resume is called twice', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    runner()->recordDecision($step, true, $step->inputHash());
    $run = Run::find($step->run_id);

    runner()->resume($run);
    runner()->resume($run); // a duplicate delivery

    expect($tool->executions)->toBe(1)
        ->and(Run::find($step->run_id)->status)->toBe(RunStatus::Completed);
});

it('answers 202 and queues a job instead of running the tool inside the request', function () {
    Queue::fake();
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])
        ->assertStatus(202);

    Queue::assertPushed(ResumeRun::class, fn (ResumeRun $job) => $job->runId === $step->run_id
        && $job->workspaceId === $this->workspace->id);
    expect($tool->executions)->toBe(0);
});

it('finishes the run when the queued job is processed, and ignores a second delivery', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    runner()->recordDecision($step, true, $step->inputHash());
    $job = new ResumeRun($step->run_id, $this->workspace->id);

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect($tool->executions)->toBe(1)
        ->and(Run::find($step->run_id)->status)->toBe(RunStatus::Completed);
});

it('marks the run failed if the resume job crashes', function () {
    $step = pausedStep(new FakeTool('risky', needsApproval: true));

    (new ResumeRun($step->run_id, $this->workspace->id))->failed(new RuntimeException('boom'));

    $run = Run::find($step->run_id);
    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error)->toContain('Job failed: boom');
});