<?php

namespace App\Actions;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateWorkspaceWithOwner
{
    /** A workspace never exists without an owner: both rows are saved together or not at all. */
    public function __invoke(User $user, string $name): Workspace
    {
        return DB::transaction(function () use ($user, $name) {
            $workspace = new Workspace(['name' => $name]);
            // Set directly, so it works whether or not "slug" is mass-assignable.
            $workspace->slug = Str::slug($name).'-'.Str::lower(Str::random(6));
            $workspace->save();

            $user->workspaces()->attach($workspace->id, ['role' => WorkspaceRole::Owner->value]);

            return $workspace;
        });
    }
}