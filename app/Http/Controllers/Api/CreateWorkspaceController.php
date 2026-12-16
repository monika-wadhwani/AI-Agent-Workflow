<?php

namespace App\Http\Controllers\Api;

use App\Actions\CreateWorkspaceWithOwner;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreateWorkspaceController extends Controller
{
    public function __invoke(Request $request, CreateWorkspaceWithOwner $createWorkspace): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);

        $workspace = $createWorkspace($request->user(), $data['name']);

        return response()->json([
            'data' => ['id' => $workspace->id, 'name' => $workspace->name, 'role' => 'owner', 'slug' => $workspace->slug],
        ], 201);
    }
}