<?php

use App\Ai\AiResponse;
use App\Enums\RunStatus;
use App\Exceptions\QuotaExceeded;
use App\Support\UsageLimiter;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeTool;

beforeEach(function () {
    $this->workspace = workspace('Acme');
    actingInWorkspace($this->workspace);
});

it('records the tokens the model reports on the run', function () {
    fakeAi(AiResponse::withText('Hi.', inputTokens: 120, outputTokens: 30));

    $run = runner()->start(newRun(newAgent()));

    expect($run->refresh()->input_tokens)->toBe(120)
        ->and($run->output_tokens)->toBe(30);
});

it('adds up tokens across every model call in a run', function () {
    useTool(new FakeTool('plain'));
    fakeAi(
        AiResponse::withToolCall('plain', inputTokens: 100, outputTokens: 10),
        AiResponse::withText('Done.', inputTokens: 200, outputTokens: 20),
    );

    $run = runner()->start(newRun(newAgent(['plain'])));

    expect($run->refresh()->input_tokens)->toBe(300)
        ->and($run->output_tokens)->toBe(30);
});

it('shows a member what the workspace used today and what its limits are', function () {
    config(['agents.limits.daily_runs' => 50, 'agents.limits.daily_tokens' => 10_000]);
    $run = newRun(newAgent());
    $run->increment('input_tokens', 500);
    $run->increment('output_tokens', 30);
    actingAsMemberOf($this->workspace);

    $this->getJson('/api/usage')
        ->assertOk()
        ->assertJsonPath('data.runs.used', 1)
        ->assertJsonPath('data.runs.limit', 50)
        ->assertJsonPath('data.tokens.used', 530)
        ->assertJsonPath('data.tokens.limit', 10_000);
});

it('refuses to start another run once the daily token allowance is used up', function () {
    config(['agents.limits.daily_tokens' => 100]);
    newRun(newAgent())->increment('input_tokens', 100);

    expect(fn () => app(UsageLimiter::class)->assertCanStartRun())->toThrow(QuotaExceeded::class);
});

it('answers 429 and queues nothing when the daily run limit is reached', function () {
    Queue::fake();
    config(['agents.limits.daily_runs' => 1]);
    $agent = newAgent();
    newRun($agent); // that is already today's one run
    actingAsMemberOf($this->workspace);

    $this->postJson("/api/agents/{$agent->id}/runs", ['input' => 'One too many'])
        ->assertStatus(429)
        ->assertJsonPath('limit', 'run');

    Queue::assertNothingPushed();
});

it('stops a run part-way when the token allowance runs out, before another paid call', function () {
    config(['agents.limits.daily_tokens' => 100]);
    $tool = new FakeTool('plain');
    useTool($tool);
    $fake = fakeAi(
        AiResponse::withToolCall('plain', inputTokens: 150, outputTokens: 20),
        AiResponse::withText('Never asked for.'),
    );

    $run = runner()->start(newRun(newAgent(['plain'])));

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error)->toContain('token limit')
        ->and($fake->calls)->toHaveCount(1);
});

it('does not count another workspace usage', function () {
    newRun(newAgent())->increment('input_tokens', 100);

    $beta = workspace('Beta');
    actingInWorkspace($beta);
    newRun(newAgent())->increment('input_tokens', 999);

    actingInWorkspace($this->workspace);
    expect(app(UsageLimiter::class)->usedToday())->toBe(['runs' => 1, 'tokens' => 100]);
});

it('starts counting from zero on a new day', function () {
    newRun(newAgent())->increment('input_tokens', 100);

    $this->travel(1)->days();

    expect(app(UsageLimiter::class)->usedToday())->toBe(['runs' => 0, 'tokens' => 0]);
});

it('slows a client that sends too many requests per minute', function () {
    config(['agents.limits.requests_per_minute' => 3]);
    $run = newRun(newAgent());
    actingAsMemberOf($this->workspace);

    foreach (range(1, 3) as $i) {
        $this->getJson("/api/runs/{$run->id}")->assertOk();
    }

    $this->getJson("/api/runs/{$run->id}")->assertStatus(429);
});