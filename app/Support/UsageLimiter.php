<?php

namespace App\Support;

use App\Exceptions\QuotaExceeded;
use App\Models\Run;

/**
 * Counts what the CURRENT workspace used today (the Run model is already tenant-scoped,
 * so another workspace's usage can never leak into these numbers).
 */
class UsageLimiter
{
    /** @return array{runs: int, tokens: int} */
    public function usedToday(): array
    {
        $today = Run::query()->where('created_at', '>=', now()->startOfDay());

        return [
            'runs' => (clone $today)->count(),
            'tokens' => (int) (clone $today)->sum('input_tokens') + (int) (clone $today)->sum('output_tokens'),
        ];
    }

    /** @return array{runs: int, tokens: int} */
    public function limits(): array
    {
        return [
            'runs' => (int) config('agents.limits.daily_runs'),
            'tokens' => (int) config('agents.limits.daily_tokens'),
        ];
    }

    public function assertCanStartRun(): void
    {
        $used = $this->usedToday();
        $max = $this->limits();

        if ($used['runs'] >= $max['runs']) {
            throw new QuotaExceeded('run', $used['runs'], $max['runs']);
        }

        if ($used['tokens'] >= $max['tokens']) {
            throw new QuotaExceeded('token', $used['tokens'], $max['tokens']);
        }
    }

    public function tokensExhausted(): bool
    {
        return $this->usedToday()['tokens'] >= $this->limits()['tokens'];
    }
}