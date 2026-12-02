<?php

namespace App\Ai;

use App\Contracts\AiProvider;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

class RetryingAiProvider implements AiProvider
{
    private const RETRYABLE_STATUSES = [429, 500, 502, 503, 504, 529];

    /** @param  Closure(int): void|null  $sleep  receives milliseconds; tests pass a no-op */
    public function __construct(
        private AiProvider $inner,
        private int $maxAttempts = 3,
        private int $baseDelayMs = 1000,
        private ?Closure $sleep = null,
    ) {}

    public function complete(array $messages, array $tools = [], ?string $system = null): AiResponse
    {
        $attempt = 1;

        while (true) {
            try {
                return $this->inner->complete($messages, $tools, $system);
            } catch (Throwable $e) {
                if ($attempt >= $this->maxAttempts || ! $this->isRetryable($e)) {
                    throw $e;
                }

                $this->pause($attempt * $this->baseDelayMs);
                $attempt++;
            }
        }
    }

    private function pause(int $milliseconds): void
    {
        $this->sleep !== null
            ? ($this->sleep)($milliseconds)
            : usleep($milliseconds * 1000);
    }

    private function isRetryable(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof ConnectionException) {
                return true;
            }

            if ($current instanceof RequestException
                && in_array($current->response->status(), self::RETRYABLE_STATUSES, true)) {
                return true;
            }
        }

        return false;
    }
}