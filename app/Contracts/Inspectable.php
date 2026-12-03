<?php

namespace App\Contracts;

interface Inspectable
{
    /** A short, human-readable description of what will happen (shown to the reviewer). */
    public function preview(array $arguments): string;

    /**
     * A fingerprint of the thing this action will change (a version, an updated_at, a hash of its content).
     * Return null when there is nothing that can drift. Throw if it cannot be read.
     */
    public function targetState(array $arguments): ?string;
}