<?php

namespace Modules\Support\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The Support module holds the AI features of Oktopus (docs/adr/0011-ai-code-in-its-own-modules-behind-the-laravel-ai-sdk.md).
 */
class SupportServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Support';

    protected string $moduleNameLower = 'support';

    public function boot(): void
    {
        $this->mergeConfigFrom(module_path($this->moduleName, 'config/config.php'), $this->moduleNameLower);
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));

        $this->limitQuestions();
    }

    public function register(): void
    {
        $this->app->register(RouteServiceProvider::class);
    }

    /**
     * One user sends `support.questions.rate_limit_per_hour` questions an hour at most. The limit counts
     * requests, not tokens: the daily token budget counts what the AI provider bills.
     */
    private function limitQuestions(): void
    {
        RateLimiter::for('support-questions', fn (Request $request): Limit => Limit::perHour(
            (int) config('support.questions.rate_limit_per_hour'),
        )->by((string) $request->user()?->getAuthIdentifier()));
    }
}
