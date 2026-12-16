<?php

namespace App\Broadcasting;

use App\Models\User;

class WorkspaceChannel
{
    /** Only members of a workspace may listen to its channel. */
    public function join(User $user, int $workspaceId): bool
    {
        return $user->workspaces()->whereKey($workspaceId)->exists();
    }
}