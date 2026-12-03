<?php

use App\Ai\AiResponse;
use App\Enums\RunStatus;
use App\Enums\StepStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Support\DriftingTool;
use Tests\Support\FakeTool;

beforeEach(function () {
    $this->workspace = workspace('Acme');
    actingInWorkspace($this->workspace);
});

it('saves a preview and a snapshot of the target when it pauses for approval', function () {
    $step = pausedStep(new DriftingTool);

    expect($step->preview)->toBe('Overwrite the record (currently v1)')
        ->and($step->target_state)->toBe(hash('sha256', 'v1'));
});

it('runs the approved tool when the target is unchanged', function () {
    $tool = new DriftingTool;
    $step = pausedStep($tool);

    runner()->approve($step, $step->inputHash());

    expect($tool->executions)->toBe(1)
        ->and($step->refresh()->status)->toBe(StepStatus::Completed);
});

it('does not run the tool when the target changed after review, and tells the model', function () {
    $tool = new DriftingTool;
    $step = pausedStep($tool);

    $tool->state = 'v2'; // someone edited the record while the approval was waiting

    $run = runner()->approve($step, $step->inputHash());

    expect($tool->executions)->toBe(0)
        ->and($step->refresh()->status)->toBe(StepStatus::Failed)
        ->and($step->output)->toContain('target changed')
        ->and($run->status)->toBe(RunStatus::Completed); // the model carries on and can ask again
});

it('logs why an approved action was not run', function () {
    Log::spy();
    $tool = new DriftingTool;
    $step = pausedStep($tool);
    $tool->state = 'v2';

    runner()->approve($step, $step->inputHash());

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['step_id'] === $step->id
            && $context['reason'] === 'target_changed');
});

it('refuses to run when the target cannot be read (fails closed)', function () {
    $tool = new DriftingTool;
    $step = pausedStep($tool);
    $tool->unreadable = true;

    runner()->approve($step, $step->inputHash());

    expect($tool->executions)->toBe(0)
        ->and($step->refresh()->status)->toBe(StepStatus::Failed);
});

it('still works for tools that have no preview or target to check', function () {
    $tool = new FakeTool('plain', needsApproval: true);
    $step = pausedStep($tool);

    runner()->approve($step, $step->inputHash());

    expect($step->preview)->toBeNull()
        ->and($step->target_state)->toBeNull()
        ->and($tool->executions)->toBe(1);
});

it('shows the reviewer what the email will say', function () {
    Mail::fake();
    fakeAi(AiResponse::withToolCall('send_email', [
        'to' => 'boss@example.com',
        'subject' => 'Report',
        'body' => 'Numbers attached.',
    ]));

    $run = runner()->start(newRun(newAgent(['send_email'])));
    $step = $run->steps()->first();

    expect($step->preview)->toContain('boss@example.com')
        ->toContain('Subject: Report')
        ->toContain('Numbers attached.')
        ->and($step->target_state)->toBeNull();
    Mail::assertNothingSent();
});