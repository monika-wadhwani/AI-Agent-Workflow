<?php

namespace App\Agents;

use App\Contracts\AiProvider;
use App\Contracts\Inspectable;
use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Exceptions\ApprovalExpired;
use App\Exceptions\ApprovalMismatch;
use App\Models\Run;
use App\Models\RunStep;
use App\Support\UsageLimiter;
use App\Ai\AiResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Drives one run: ask the model, run its tool calls, feed results back,
 * and stop for human approval when a tool requires it.
 *
 * Known limitation: if a model returns several tool calls in one turn and an
 * earlier one needs approval, the later ones are dropped and the model re-asks.
 */
class AgentRunner
{
    public function __construct(
        private AiProvider $ai,
        private ToolRegistry $tools,
    ) {}

    public function start(Run $run): Run
    {
        $run->transitionTo(RunStatus::Running);

        return $this->execute($run);
    }

    /** Run the loop for a run that is already Running (a queue job claims it first). */
    public function execute(Run $run): Run
    {
        return $this->loop($run);
    }

    // public function approve(RunStep $step, ?string $expectedHash = null): Run
    // {
    //     return $this->resolve($step, approved: true, expectedHash: $expectedHash);
    // }

    // public function reject(RunStep $step): Run
    // {
    //     return $this->resolve($step, approved: false);
    // }

    /**
     * If this step has been waiting past its deadline, expire it and fail the run.
     * Returns true when it expired just now. Safe to call for any step, any time.
     */
    public function expireIfDue(RunStep $step): bool
    {
        return DB::transaction(function () use ($step) {
            $locked = RunStep::lockForUpdate()->find($step->id);

            if ($locked === null
                || $locked->status !== StepStatus::WaitingApproval
                || $locked->expires_at === null
                || $locked->expires_at->isFuture()) {
                return false;
            }

            $locked->update([
                'status' => StepStatus::Expired,
                'output' => 'Approval expired before anyone answered.',
            ]);

            $run = $locked->run;

            if (! $run->status->isFinished()) {
                $run->error = 'Approval expired: nobody answered in time.';
                $run->transitionTo(RunStatus::Failed);
            }

            return true;
        });
    }

    // private function resolve(RunStep $step, bool $approved, ?string $expectedHash = null): Run
    // {
    //     if ($this->expireIfDue($step)) {
    //         $this->logRefusal($step, $approved, 'expired');

    //         throw new ApprovalExpired('This approval expired before anyone answered.');
    //     }

    //     try {
    //         $step = $this->claim($step, $approved, $expectedHash);
    //     } catch (ApprovalMismatch $e) {
    //         $this->logRefusal($step, $approved, 'arguments_changed');

    //         throw $e;
    //     } catch (LogicException $e) {
    //         $this->logRefusal($step, $approved, 'not_waiting');

    //         throw $e;
    //     }

    //     $run = $step->run;

    //     if ($approved) {
    //         $this->runTool($step);
    //     }

    //     $run->transitionTo(RunStatus::Running);

    //     return $this->loop($run);
    // }

    /** Lock the step, check it is still waiting, and record the decision so only one caller can win. */
    private function claim(RunStep $step, bool $approved, ?string $expectedHash): RunStep
    {
        return DB::transaction(function () use ($step, $approved, $expectedHash) {
            $locked = RunStep::lockForUpdate()->find($step->id);
            $run = $locked?->run;

            if ($locked === null
                || $locked->status !== StepStatus::WaitingApproval
                || $run->status !== RunStatus::WaitingApproval) {
                throw new LogicException('This step is not waiting for approval.');
            }
            // Compared under the lock: what runs is exactly what the human saw.
            if ($approved && $expectedHash !== null && ! hash_equals($locked->inputHash(), $expectedHash)) {
                throw new ApprovalMismatch('The step changed after you reviewed it. Reload and review it again.');
            }

            $locked->update($approved
                ? ['status' => StepStatus::Approved]
                : ['status' => StepStatus::Rejected, 'output' => 'Rejected by a human reviewer.']);

            return $locked;
        });
    }
    /**
     * Only one caller can move a run from "waiting for approval" to "running".
     * Returns the approved steps now ours to run, or null if someone else got there first
     * (or the human has not answered yet).
     */
    private function claimForResume(Run $run): ?Collection
    {
        return DB::transaction(function () use ($run) {
            $locked = Run::lockForUpdate()->find($run->id);

            if ($locked === null || $locked->status !== RunStatus::WaitingApproval) {
                return null;
            }

            $steps = $locked->steps()->get();

            if ($steps->contains('status', StepStatus::WaitingApproval)) {
                return null; // a human still has to answer
            }

            $approved = $steps->where('status', StepStatus::Approved)->values();

            if ($approved->isEmpty() && ! $steps->contains('status', StepStatus::Rejected)) {
                return null; // nothing was decided
            }

            // "pending" now means: claimed, the tool may be running. Nothing else will touch it.
            foreach ($approved as $step) {
                $step->update(['status' => StepStatus::Pending]);
            }

            $locked->transitionTo(RunStatus::Running);

            return $approved;
        });
    }
    
    private function targetStillMatches(RunStep $step): bool
    {
        if ($step->target_state === null) {
            return true; // nothing was snapshotted, nothing to compare
        }

        $tool = $this->tools->get($step->tool_name);

        try {
            $now = $tool instanceof Inspectable ? $tool->targetState($step->input ?? []) : null;
        } catch (Throwable) {
            $now = null; // cannot read it: fail closed
        }

        if ($now !== null && hash_equals($step->target_state, $now)) {
            return true;
        }

        Log::warning('Approved action not run', [
            'step_id' => $step->id,
            'run_id' => $step->run_id,
            'workspace_id' => $step->workspace_id,
            'reason' => 'target_changed',
        ]);

        $step->update([
            'status' => StepStatus::Failed,
            'output' => 'Not run: the target changed after the approval was given. Ask for a fresh review.',
        ]);

        return false;
    }

    private function logRefusal(RunStep $step, bool $approved, string $reason): void
    {
        Log::warning('Approval decision refused', [
            'step_id' => $step->id,
            'run_id' => $step->run_id,
            'workspace_id' => $step->workspace_id,
            'decision' => $approved ? 'approve' : 'reject',
            'reason' => $reason,
        ]);
    }

    private function loop(Run $run): Run
    {
        $agent = $run->agent;

        try {
            while ($run->steps()->count() < $agent->max_steps) {
                // Stop before paying for another model call if today's token allowance is gone.
                if (app(UsageLimiter::class)->tokensExhausted()) {
                    $run->error = 'Daily token limit reached for this workspace.';
                    $run->transitionTo(RunStatus::Failed);

                    return $run;
                }
                $response = $this->ai->complete(
                    $this->messages($run),
                    $this->tools->definitionsFor($agent->tools),
                    $agent->instructions,
                );
                $this->recordUsage($run, $response);

                if (! $response->hasToolCalls()) {
                    $run->output = $response->text;
                    $run->transitionTo(RunStatus::Completed);

                    return $run;
                }

                foreach ($response->toolCalls as $call) {
                    $tool = in_array($call->name, $agent->tools, true) ? $this->tools->get($call->name) : null;

                    $status = match (true) {
                        $tool === null => StepStatus::Failed,
                        $tool->requiresApproval() => StepStatus::WaitingApproval,
                        default => StepStatus::Pending,
                    };

                    $review = ($status === StepStatus::WaitingApproval && $tool instanceof Inspectable)
                    ? ['preview' => $tool->preview($call->arguments), 'target_state' => $tool->targetState($call->arguments)]
                    : [];

                    $step = $run->steps()->create([
                        'position' => $run->steps()->count() + 1,
                        'tool_call_id' => $call->id,
                        'tool_name' => $call->name,
                        'input' => $call->arguments,
                        'status' => $status,
                        'output' => $tool === null ? "Tool [{$call->name}] is not available to this agent." : null,
                        'expires_at' => $status === StepStatus::WaitingApproval
                            ? now()->addMinutes((int) config('agents.approval_ttl_minutes'))
                            : null,
                        ...$review,
                    ]);

                    if ($status === StepStatus::WaitingApproval) {
                        $run->transitionTo(RunStatus::WaitingApproval);

                        return $run;
                    }

                    if ($status === StepStatus::Pending) {
                        $this->runTool($step);
                    }
                }
            }

            $run->error = "Step limit of {$agent->max_steps} reached.";
            $run->transitionTo(RunStatus::Failed);
        } catch (Throwable $e) {
            if (! $run->status->isFinished()) {
                $run->error = $e->getMessage();
                $run->transitionTo(RunStatus::Failed);
            }
        }

        return $run;
    }

    /** Run one tool; failures become step output so the model can recover. */
    private function runTool(RunStep $step): void
    {
        $tool = $this->tools->get($step->tool_name);

        if ($tool === null) {
            $step->update(['status' => StepStatus::Failed, 'output' => "Tool [{$step->tool_name}] is not available."]);

            return;
        }

        try {
            $step->update(['status' => StepStatus::Completed, 'output' => $tool->execute($step->input ?? [])]);
        } catch (Throwable $e) {
            $step->update(['status' => StepStatus::Failed, 'output' => 'Error: '.$e->getMessage()]);
        }
    }

    /** Rebuild the provider-neutral conversation from the saved steps. */
    private function messages(Run $run): array
    {
        $messages = [['role' => 'user', 'content' => $run->input]];

        foreach ($run->steps()->get() as $step) {
            $messages[] = [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [['id' => $step->tool_call_id, 'name' => $step->tool_name, 'arguments' => $step->input]],
            ];
            $messages[] = ['role' => 'tool', 'tool_call_id' => $step->tool_call_id, 'content' => $step->output ?? ''];
        }

        return $messages;
    }

        /** Approve and carry on right now (used by tests and the CLI; the API records, then queues a job). */
    public function approve(RunStep $step, ?string $expectedHash = null): Run
    {
        $run = $this->recordDecision($step, approved: true, expectedHash: $expectedHash);

        return $this->resume($run);
    }

    public function reject(RunStep $step): Run
    {
        $run = $this->recordDecision($step, approved: false);

        return $this->resume($run);
    }

    /** Write down the human's answer. Nothing runs yet. */
    public function recordDecision(RunStep $step, bool $approved, ?string $expectedHash = null): Run
    {
        if ($this->expireIfDue($step)) {
            $this->logRefusal($step, $approved, 'expired');

            throw new ApprovalExpired('This approval expired before anyone answered.');
        }

        try {
            $step = $this->claim($step, $approved, $expectedHash);
        } catch (ApprovalMismatch $e) {
            $this->logRefusal($step, $approved, 'arguments_changed');

            throw $e;
        } catch (LogicException $e) {
            $this->logRefusal($step, $approved, 'not_waiting');

            throw $e;
        }

        return $step->run;
    }

    /** Carry on after a human answered. Safe to call twice: only the first call does anything. */
    public function resume(Run $run): Run
    {
        $approved = $this->claimForResume($run);

        if ($approved === null) {
            return $run->refresh();
        }

        foreach ($approved as $step) {
            if ($this->targetStillMatches($step)) {
                $this->runTool($step);
            }
        }

        return $this->loop($run->refresh());
    }

    private function recordUsage(Run $run, AiResponse $response): void
    {
        if ($response->inputTokens > 0) {
            $run->increment('input_tokens', $response->inputTokens);
        }

        if ($response->outputTokens > 0) {
            $run->increment('output_tokens', $response->outputTokens);
        }
    }
}
