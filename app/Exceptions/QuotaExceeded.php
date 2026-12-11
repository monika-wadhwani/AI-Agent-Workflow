<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A workspace used up its daily allowance. Laravel turns this into a 429 by itself. */
class QuotaExceeded extends RuntimeException
{
    public function __construct(
        public readonly string $limit,   // "run" or "token"
        public readonly int $used,
        public readonly int $max,
    ) {
        parent::__construct("This workspace reached its daily {$limit} limit ({$used} of {$max}). Try again tomorrow.");
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'limit' => $this->limit,
            'used' => $this->used,
            'max' => $this->max,
        ], 429, [
            'Retry-After' => (string) (int) ceil(now()->diffInSeconds(now()->addDay()->startOfDay())),
        ]);
    }
}