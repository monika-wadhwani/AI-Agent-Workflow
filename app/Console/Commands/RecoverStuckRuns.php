<?php

namespace App\Console\Commands;

use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Jobs\ExecuteRun;
use App\Jobs\ResumeRun;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverStuckRuns extends Command
{
    protected $signature = 'agents:recover-stuck-runs';

    protected $description = 'Re-queue work the queue lost, and fail runs whose worker died';

    public function handle(CurrentWorkspace $current): int
    {
        $minutes = (int) config('agents.stuck_after_minutes');
        $cutoff = now()->subMinutes($minutes);
        $requeued = 0;
        $failed = 0;

        // 1. A human answered, but the "carry on" job never ran. Safe to queue again:
        //    the first worker to claim the run wins, any other does nothing.
        RunStep::withoutGlobalScopes()
            ->where('status', StepStatus::Approved->value)
            ->where('updated_at', '<', $cutoff)
            ->whereIn('run_id', Run::withoutGlobalScopes()
                ->select('id')
                ->where('status', RunStatus::WaitingApproval->value))
            ->lazyById(100)
            ->each(function (RunStep $step) use (&$requeued) {
                ResumeRun::dispatch($step->run_id, $step->workspace_id);
                $step->touch(); // wait another full window before trying again
                $requeued++;
            });

        // 2. A run was created but no worker ever started it. Same idea.
        Run::withoutGlobalScopes()
            ->where('status', RunStatus::Pending->value)
            ->where('updated_at', '<', $cutoff)
            ->lazyById(100)
            ->each(function (Run $run) use (&$requeued) {
                ExecuteRun::dispatch($run->id, $run->workspace_id);
                $run->touch();
                $requeued++;
            });

        // 3. A run says "running" but nothing has happened for a long time: the worker died.
        //    We cannot retry it (a tool may already have run), so we fail it honestly.
        Run::withoutGlobalScopes()
            ->where('status', RunStatus::Running->value)
            ->where('updated_at', '<', $cutoff)
            ->lazyById(100)
            ->each(function (Run $run) use ($current, $cutoff, $minutes, &$failed) {
                $workspace = Workspace::find($run->workspace_id);

                if ($workspace === null) {
                    return;
                }

                $current->runAs($workspace, function () use ($run, $cutoff, $minutes, &$failed) {
                    DB::transaction(function () use ($run, $cutoff, $minutes, &$failed) {
                        $fresh = Run::lockForUpdate()->find($run->id);

                        if ($fresh === null
                            || $fresh->status !== RunStatus::Running
                            || $fresh->updated_at->gte($cutoff)) {
                            return; // it moved on while we were looking
                        }

                        $fresh->error = "Run stalled: no progress for {$minutes} minutes. A worker may have crashed.";
                        $fresh->transitionTo(RunStatus::Failed);
                        $failed++;
                    });
                });
            });

        $this->info("Re-queued {$requeued} run(s), failed {$failed} stalled run(s).");

        return self::SUCCESS;
    }
}