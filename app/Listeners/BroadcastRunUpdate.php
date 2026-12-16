<?php

namespace App\Listeners;

use App\Events\RunStatusChanged;
use App\Events\RunUpdated;

/** Turns the internal "status changed" event into a safe broadcast. Laravel finds this class by itself. */
class BroadcastRunUpdate
{
    public function handle(RunStatusChanged $event): void
    {
        RunUpdated::dispatch(
            $event->run->id,
            $event->run->workspace_id,
            $event->run->agent_id,
            $event->from->value,
            $event->to->value,
        );
    }
}