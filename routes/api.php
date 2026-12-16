<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CreateWorkspaceController;
use App\Http\Controllers\Api\RunController;
use App\Http\Controllers\Api\StepApprovalController;
use App\Http\Controllers\Api\UsageController;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('workspaces', CreateWorkspaceController::class);
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::middleware(['auth:sanctum', 'workspace', 'throttle:workspace'])->group(function () {
    Route::get('/workspace', function (Request $request, CurrentWorkspace $current) {
        $workspace = Workspace::findOrFail($current->id());

        return [
            'id' => $workspace->id,
            'name' => $workspace->name,
            'slug' => $workspace->slug,
            'role' => $request->user()->roleIn($workspace)?->value,
        ];
    });
    Route::get('runs', [RunController::class, 'index']);
    Route::post('/agents', [AgentController::class, 'store']);
    Route::post('/agents/{agent}/runs', [RunController::class, 'store']);
    Route::get('/runs/{run}', [RunController::class, 'show']);
    Route::post('/steps/{step}/approve', [StepApprovalController::class, 'approve']);
    Route::post('/steps/{step}/reject', [StepApprovalController::class, 'reject']);
    Route::get('usage', UsageController::class);
});

