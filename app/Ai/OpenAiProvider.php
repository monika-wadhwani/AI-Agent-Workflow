<?php

namespace App\Ai;

use App\Ai\ToolCall;
use App\Contracts\AiProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAiProvider implements AiProvider
{
    public function __construct(
        private string $apiKey,
        private string $model,
        private int $maxTokens = 1024,
        private string $baseUrl = 'https://api.openai.com/v1',
    ) {}

    public function complete(array $messages, array $tools = [], ?string $system = null): AiResponse
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY is not set.');
        }

        $payload = array_filter([
            'model' => $this->model,
            'max_completion_tokens' => $this->maxTokens,
            'messages' => $this->toOpenAiMessages($messages, $system),
            'tools' => $this->toOpenAiTools($tools),
        ], fn ($value) => $value !== null && $value !== [] && $value !== '');

        $response = Http::withToken($this->apiKey)
            ->timeout(60)
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/') . '/chat/completions', $payload);

        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'OpenAI API error (%d): %s',
                $response->status(),
                $response->json('error.message', 'no details'),
            ));
        }

        return $this->toAiResponse($response->json());
    }

    /** Our diary-style messages -> OpenAI's message format. */
    private function toOpenAiMessages(array $messages, ?string $system = null): array
    {
        $converted = [];

        if ($system !== null && $system !== '') {
            $converted[] = [
                'role' => 'system',
                'content' => $system,
            ];
        }

        foreach ($messages as $message) {
            $converted[] = match ($message['role']) {
                'system' => [
                    'role' => 'system',
                    'content' => (string) $message['content'],
                ],

                'user' => [
                    'role' => 'user',
                    'content' => (string) $message['content'],
                ],

                'assistant' => $this->assistantMessage($message),

                'tool' => [
                    'role' => 'tool',
                    'tool_call_id' => $message['tool_call_id'],
                    'content' => (string) $message['content'],
                ],

                default => throw new RuntimeException(
                    "Unknown message role [{$message['role']}]."
                ),
            };
        }

        return $converted;
    }

    /** Convert assistant messages and tool calls to OpenAI's format. */
    private function assistantMessage(array $message): array
    {
        $assistant = [
            'role' => 'assistant',
            'content' => $message['content'] ?? null,
        ];

        if (! empty($message['tool_calls'])) {
            $assistant['tool_calls'] = array_map(function (array $call) {
                return [
                    'id' => $call['id'],
                    'type' => 'function',
                    'function' => [
                        'name' => $call['name'],
                        'arguments' => json_encode(
                            (object) $call['arguments'],
                            JSON_THROW_ON_ERROR
                        ),
                    ],
                ];
            }, array_values($message['tool_calls']));
        }

        return $assistant;
    }

    /** Our tool definitions -> OpenAI's function calling format. */
    private function toOpenAiTools(array $tools): array
    {
        return array_map(function (array $tool) {
            $schema = $tool['parameters'] + ['type' => 'object'];

            if (isset($schema['properties']) && $schema['properties'] === []) {
                $schema['properties'] = (object) [];
            }

            return [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => $schema,
                ],
            ];
        }, array_values($tools));
    }

    /** OpenAI's answer -> our AiResponse. */
    private function toAiResponse(array $body): AiResponse
    {
        $message = data_get($body, 'choices.0.message');

        if (! is_array($message)) {
            throw new RuntimeException(
                'Invalid response received from OpenAI API.'
            );
        }

        $text = $message['content'] ?? null;
        $toolCalls = [];

        foreach ($message['tool_calls'] ?? [] as $call) {
            $arguments = json_decode(
                $call['function']['arguments'] ?? '{}',
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (! is_array($arguments)) {
                throw new RuntimeException(
                    'Invalid tool arguments received from OpenAI API.'
                );
            }

            $toolCalls[] = new ToolCall(
                $call['id'],
                $call['function']['name'],
                $arguments
            );
        }

        return new AiResponse(
            text: $text === '' ? null : $text,
            toolCalls: $toolCalls,
            inputTokens: (int) data_get($body, 'usage.prompt_tokens', 0),
            outputTokens: (int) data_get($body, 'usage.completion_tokens', 0)
        );
    }
}