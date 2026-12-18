<?php

namespace Modules\Ai\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Ai\Console\ContextRunsCommand;
use Modules\Ai\Console\ContextShowCommand;
use Modules\Ai\Console\EvalCommand;
use Modules\Ai\Console\EvalCompareCommand;
use Modules\Ai\Console\EvalRunsCommand;
use Modules\Ai\Console\EvalShowCommand;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Support\Pricing;

/**
 * The Ai module holds what each AI feature of Oktopus shares (docs/adr/0011-ai-code-in-its-own-modules-behind-the-laravel-ai-sdk.md).
 * It starts with the evals: the commands ai:eval, ai:eval:runs, ai:eval:show and ai:eval:compare, the registry where
 * a feature module registers its evals, the tables of the stored runs, and the price table of the models
 * (config/prices.php).
 *
 * It has the context inspector (ADR 0018): the middleware InspectContext that each agent has last, the table
 * context_steps, and the commands ai:context:runs and ai:context:show (config/inspector.php).
 */
class AiServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Ai';

    protected string $moduleNameLower = 'ai';

    public function register(): void
    {
        $this->mergeConfigFrom(module_path($this->moduleName, 'config/evals.php'), 'evals');
        $this->mergeConfigFrom(module_path($this->moduleName, 'config/prices.php'), 'prices');
        $this->mergeConfigFrom(module_path($this->moduleName, 'config/inspector.php'), 'inspector');

        $this->app->singleton(EvalRegistry::class);
        $this->app->bind(Pricing::class, fn (): Pricing => new Pricing((array) config('prices.models')));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                EvalCommand::class,
                EvalRunsCommand::class,
                EvalShowCommand::class,
                EvalCompareCommand::class,
                ContextRunsCommand::class,
                ContextShowCommand::class,
            ]);
        }
    }
}
