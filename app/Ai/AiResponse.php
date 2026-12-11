<?php

namespace App\Ai;

use App\Ai\ToolCall;

final readonly class AiResponse
{
    /** @param list<ToolCall> $toolCalls */
    public function __construct(
        public ?string $text = null,
        public array $toolCalls = [],
        public int $inputTokens = 0,   // new
        public int $outputTokens = 0,  // new
    ) {}

    public static function withText(string $text, int $inputTokens = 0, int $outputTokens = 0): self
    {
        return new self(text: $text, inputTokens: $inputTokens, outputTokens: $outputTokens);
    }

    /** @param array<string, mixed> $arguments */
    public static function withToolCall(
        string $name,
        array $arguments = [],
        ?string $id = null,
        int $inputTokens = 0,
        int $outputTokens = 0,
    ): self {
        return new self(
            toolCalls: [new ToolCall($id ?? 'call_'.bin2hex(random_bytes(4)), $name, $arguments)],
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
        );
    }

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }
}