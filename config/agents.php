<?php

return [

    /*
    | How long a run may sit without any progress before the janitor steps in.
    | Keep this comfortably above the job timeout (120 seconds).
    */
    'stuck_after_minutes' => (int) env('AGENT_STUCK_AFTER_MINUTES', 10),

    /*
    | How long a human has to approve or reject a risky tool call
    | before the run fails. Default: 24 hours.
    */
    'approval_ttl_minutes' => (int) env('AGENT_APPROVAL_TTL_MINUTES', 1440),

];
