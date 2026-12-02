<?php

namespace App\Providers;

use App\Agents\ToolRegistry;
use App\Ai\AnthropicAiProvider;
use App\Ai\RetryingAiProvider;
use App\Ai\Tools\HttpGetTool;
use App\Ai\Tools\SendEmailTool;
use App\Contracts\AiProvider;
use App\Support\CurrentWorkspace;
use Illuminate\Support\ServiceProvider;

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
        //
    }
}
