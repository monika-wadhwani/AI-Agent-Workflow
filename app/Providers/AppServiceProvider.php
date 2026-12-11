<?php

namespace App\Providers;

use App\Agents\ToolRegistry;
use App\Ai\AnthropicAiProvider;
use App\Ai\RetryingAiProvider;
use App\Ai\Tools\HttpGetTool;
use App\Ai\Tools\SendEmailTool;
use App\Contracts\AiProvider;
use App\Support\CurrentWorkspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
        $this->app->singleton(ToolRegistry::class, fn () => (new ToolRegistry)
        ->register(new HttpGetTool)
        ->register(new SendEmailTool));
        $this->app->singleton(CurrentWorkspace::class);
        $this->app->bind(AiProvider::class, fn ($app) => new RetryingAiProvider($app->make(AnthropicAiProvider::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
        ->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        
        RateLimiter::for('workspace', fn (Request $request) => Limit::perMinute((int) config('agents.limits.requests_per_minute'))
        ->by(($request->user()?->id ?? 'guest').'|'.$request->header('X-Workspace')));
        
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(20)->by($request->ip()));
    }
}
