<?php

namespace Tests\Support;

use App\Contracts\Inspectable;
use RuntimeException;

/** A risky tool that acts on "a record" whose state we can change between review and approval. */
class DriftingTool extends FakeTool implements Inspectable
{
    public string $state = 'v1';

    public bool $unreadable = false;

    public function __construct()
    {
        parent::__construct('drifty', needsApproval: true);
    }

    public function preview(array $arguments): string
    {
        return "Overwrite the record (currently {$this->state})";
    }

    public function targetState(array $arguments): ?string
    {
        if ($this->unreadable) {
            throw new RuntimeException('cannot read the record');
        }

        return hash('sha256', $this->state);
    }
}