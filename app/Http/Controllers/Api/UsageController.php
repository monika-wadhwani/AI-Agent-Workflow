<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\UsageLimiter;
use Illuminate\Http\JsonResponse;

class UsageController extends Controller
{
    public function __invoke(UsageLimiter $limiter): JsonResponse
    {
        $used = $limiter->usedToday();
        $max = $limiter->limits();

        return response()->json(['data' => [
            'runs' => ['used' => $used['runs'], 'limit' => $max['runs']],
            'tokens' => ['used' => $used['tokens'], 'limit' => $max['tokens']],
            'resets_at' => now()->addDay()->startOfDay()->toIso8601String(),
        ]]);
    }
}