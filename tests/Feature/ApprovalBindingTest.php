<?php

use App\Enums\StepStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\ApprovalMismatch;
use App\Models\RunStep;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeTool;

beforeEach(function () {
    $this->workspace = workspace('Acme');
    actingInWorkspace($this->workspace);
});

it('gives the same fingerprint no matter the order of the arguments', function () {
    $a = new RunStep(['tool_name' => 'send_email', 'input' => ['to' => 'a@x.com', 'body' => 'hi']]);
    $b = new RunStep(['tool_name' => 'send_email', 'input' => ['body' => 'hi', 'to' => 'a@x.com']]);

    expect($a->inputHash())->toBe($b->inputHash());
});

it('gives a different fingerprint when an argument changes', function () {
    $a = new RunStep(['tool_name' => 'send_email', 'input' => ['to' => 'a@x.com']]);
    $b = new RunStep(['tool_name' => 'send_email', 'input' => ['to' => 'evil@x.com']]);

    expect($a->inputHash())->not->toBe($b->inputHash());
});

it('runs the tool when the approval names the exact arguments', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);

    runner()->approve($step, $step->inputHash());

    expect($tool->executions)->toBe(1);
});

it('refuses an approval for arguments that have since changed, and logs it', function () {
    Log::spy();
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    $seenByHuman = $step->inputHash();

    $step->update(['input' => ['to' => 'someone-else@x.com']]);

    expect(fn () => runner()->approve($step, $seenByHuman))->toThrow(ApprovalMismatch::class);

    expect($tool->executions)->toBe(0)
        ->and($step->refresh()->status)->toBe(StepStatus::WaitingApproval);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['reason'] === 'arguments_changed');
});

it('rejects an API approval that does not say which arguments were approved', function () {
    $step = pausedStep(new FakeTool('risky', needsApproval: true));
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/approve")
        ->assertStatus(422)
        ->assertJsonValidationErrors('input_hash');
});

it('answers 409 when the API approval names different arguments', function () {
    $tool = new FakeTool('risky', needsApproval: true);
    $step = pausedStep($tool);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => str_repeat('0', 64)])
        ->assertStatus(409);

    expect($tool->executions)->toBe(0);
});