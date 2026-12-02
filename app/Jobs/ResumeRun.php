<?php

namespace App\Jobs;

use App\Agents\AgentRunner;
use App\Enums\RunStatus;
use App\Models\Run;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class ResumeRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly int $runId,
        public readonly int $workspaceId,
    ) {}

    public function handle(AgentRunner $runner, CurrentWorkspace $current): void
    {
        $workspace = Workspace::findOrFail($this->workspaceId);

        $current->runAs($workspace, function () use ($runner) {
            $run = Run::find($this->runId);

            if ($run === null) {
                return;
            }

            $runner->resume($run); // does nothing if another worker already took it
        });
    }

    public function failed(Throwable $e): void
    {
        $workspace = Workspace::find($this->workspaceId);

        if ($workspace === null) {
            return;
        }

        app(CurrentWorkspace::class)->runAs($workspace, function () use ($e) {
            $run = Run::find($this->runId);

            if ($run === null || $run->status->isFinished()) {
                return;
            }

            $run->error = 'Job failed: '.$e->getMessage();
            $run->transitionTo(RunStatus::Failed);
        });
    }
}