<?php

namespace App\Providers;

use App\Agents\ToolRegistry;
use App\Ai\OpenAiProvider;
use App\Ai\RetryingAiProvider;
use App\Ai\Tools\HttpGetTool;
use App\Ai\Tools\SendEmailTool;
use App\Contracts\AiProvider;
use App\Events\RunStatusChanged;
use App\Listeners\BroadcastRunUpdate;
use App\Support\CurrentWorkspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register available AI tools
        $this->app->singleton(ToolRegistry::class, fn () => (new ToolRegistry)
            ->register(new HttpGetTool)
            ->register(new SendEmailTool)
        );

        // Register current workspace
        $this->app->singleton(CurrentWorkspace::class);

        // Register OpenAI Provider
        $this->app->singleton(OpenAiProvider::class, function ($app) {
            return new OpenAiProvider(
                apiKey: (string) config('services.openai.api_key'),
                model: config('services.openai.model', 'gpt-4o-mini'),
                maxTokens: (int) config('services.openai.max_tokens', 1024),
                baseUrl: config(
                    'services.openai.base_url',
                    'https://api.openai.com/v1'
                ),
            );
        });

        // Wrap OpenAI Provider with retry functionality
        $this->app->bind(AiProvider::class, fn ($app) =>
            new RetryingAiProvider(
                $app->make(OpenAiProvider::class)
            )
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) =>
            Limit::perMinute(5)
                ->by(
                    Str::lower((string) $request->input('email'))
                    .'|'.$request->ip()
                )
        );

        RateLimiter::for('workspace', fn (Request $request) =>
            Limit::perMinute((int) config('agents.limits.requests_per_minute'))
                ->by(
                    ($request->user()?->id ?? 'guest')
                    .'|'.$request->header('X-Workspace')
                )
        );

        RateLimiter::for('register', fn (Request $request) =>
            Limit::perHour(20)->by($request->ip())
        );

        Event::listen(
            RunStatusChanged::class,
            BroadcastRunUpdate::class
        );
    }
}