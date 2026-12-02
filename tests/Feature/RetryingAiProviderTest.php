<?php

use App\Ai\AiResponse;
use App\Ai\RetryingAiProvider;
use App\Contracts\AiProvider;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/** A provider that plays back scripted outcomes: an exception is thrown, a response is returned. */
function scriptedProvider(array $outcomes): AiProvider
{
    return new class($outcomes) implements AiProvider
    {
        public int $calls = 0;

        public function __construct(private array $outcomes) {}

        public function complete(array $messages, array $tools = [], ?string $system = null): AiResponse
        {
            $this->calls++;
            $next = array_shift($this->outcomes);

            if ($next instanceof Throwable) {
                throw $next;
            }

            return $next;
        }
    };
}

function httpError(int $status): RequestException
{
    return new RequestException(new Response(new PsrResponse($status)));
}

it('retries a temporary failure and then succeeds, waiting a little longer each time', function () {
    $inner = scriptedProvider([httpError(429), new ConnectionException('timeout'), AiResponse::withText('ok')]);
    $waits = [];
    $provider = new RetryingAiProvider($inner, 3, 1000, function (int $ms) use (&$waits) {
        $waits[] = $ms;
    });

    $response = $provider->complete([['role' => 'user', 'content' => 'hi']]);

    expect($response->text)->toBe('ok')
        ->and($inner->calls)->toBe(3)
        ->and($waits)->toBe([1000, 2000]);
});

it('gives up after the maximum attempts and rethrows the last error', function () {
    $inner = scriptedProvider([httpError(503), httpError(503), httpError(503), AiResponse::withText('never')]);
    $provider = new RetryingAiProvider($inner, 3, 0, fn () => null);

    expect(fn () => $provider->complete([]))->toThrow(RequestException::class);
    expect($inner->calls)->toBe(3);
});

it('does not retry a real mistake such as a bad request', function () {
    $inner = scriptedProvider([httpError(400), AiResponse::withText('never')]);
    $provider = new RetryingAiProvider($inner, 3, 0, fn () => null);

    expect(fn () => $provider->complete([]))->toThrow(RequestException::class);
    expect($inner->calls)->toBe(1);
});