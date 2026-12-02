<?php

use App\Ai\AiResponse;
use App\Enums\RunStatus;
use App\Enums\WorkspaceRole;
use App\Mail\AgentEmail;
use App\Models\Workspace;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    config(['queue.default' => 'sync']); // run the resume job inline so tests can see the result
    $this->workspace = workspace('Acme');
});

/** A run that has already paused, waiting for a human. */
function pausedRun(Workspace $workspace): array
{
    actingInWorkspace($workspace);
    $agent = newAgent(['send_email']);
    fakeAi(
        AiResponse::withToolCall('send_email', [
            'to' => 'boss@example.com',
            'subject' => 'Report',
            'body' => 'Numbers attached.',
        ], 'call_1'),
        AiResponse::withText('Report sent.'),
    );
    $run = runner()->start(newRun($agent));

    return [$run, $run->steps()->first()];
}

it('lets an owner approve a waiting step, which sends the email', function () {
    [$run, $step] = pausedRun($this->workspace);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])
    ->assertAccepted()
    ->assertJsonPath('data.status', 'completed')
    ->assertJsonPath('data.output', 'Report sent.');

    Mail::assertSent(AgentEmail::class, 1);
});

it('stops a plain member from approving', function () {
    [$run, $step] = pausedRun($this->workspace);
    actingAsMemberOf($this->workspace, WorkspaceRole::Member);

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])->assertForbidden();

    Mail::assertNothingSent();
});

it('lets an owner reject, and nothing is sent', function () {
    [$run, $step] = pausedRun($this->workspace);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/reject")
        ->assertAccepted()
        ->assertJsonPath('data.steps.0.status', 'rejected');

    Mail::assertNothingSent();
});

it('answers 409 when the step was already decided', function () {
    [$run, $step] = pausedRun($this->workspace);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);
    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])->assertAccepted();

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])->assertStatus(409);

    Mail::assertSent(AgentEmail::class, 1); // never sent twice
});

it('refuses a late approval after the run has failed', function () {
    [$run, $step] = pausedRun($this->workspace);
    $run->transitionTo(RunStatus::Failed);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])->assertStatus(409);

    Mail::assertNothingSent();
});

it('cannot touch a step from another workspace', function () {
    [$run, $step] = pausedRun(workspace('Other'));
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])->assertNotFound();

    Mail::assertNothingSent();
});

it('answers 410 when the approval window has passed', function () {
    [$run, $step] = pausedRun($this->workspace);
    actingAsMemberOf($this->workspace, WorkspaceRole::Owner);

    $this->travel(25)->hours();

    $this->postJson("/api/steps/{$step->id}/approve", ['input_hash' => $step->inputHash()])->assertStatus(410);

    Mail::assertNothingSent();
});
