<?php

namespace App\Http\Controllers\Api;

use App\Agents\AgentRunner;
use App\Exceptions\ApprovalExpired;
use App\Exceptions\ApprovalMismatch;
use App\Http\Controllers\Controller;
use App\Http\Resources\RunResource;
use App\Jobs\ResumeRun;
use App\Models\RunStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

class StepApprovalController extends Controller
{
    public function approve(Request $request, string $step, AgentRunner $runner): JsonResponse
    {
        $model = $this->load($step);
        $data = $request->validate(['input_hash' => ['required', 'string']]);

        return $this->decide(fn () => $runner->recordDecision($model, true, $data['input_hash']));
    }

    public function reject(string $step, AgentRunner $runner): JsonResponse
    {
        $model = $this->load($step);

        return $this->decide(fn () => $runner->recordDecision($model, false));
    }

    private function load(string $id): RunStep
    {
        $step = RunStep::findOrFail($id);
        Gate::authorize('decide', $step);

        return $step;
    }

    /** Record the answer fast, hand the slow part to the queue. */
    private function decide(callable $action): JsonResponse
    {
        try {
            $run = $action();
        } catch (ApprovalExpired $e) {
            abort(410, $e->getMessage());
        } catch (ApprovalMismatch $e) {
            abort(409, $e->getMessage());
        } catch (LogicException $e) {
            abort(409, $e->getMessage());
        }

        ResumeRun::dispatch($run->id, $run->workspace_id);

        return (new RunResource($run->refresh()->load('steps')))
            ->response()
            ->setStatusCode(202);
    }
}