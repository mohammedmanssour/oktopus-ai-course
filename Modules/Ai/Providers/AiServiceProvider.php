<?php

namespace Modules\Ai\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Ai\Console\EvalCommand;
use Modules\Ai\Console\EvalRunsCommand;
use Modules\Ai\Console\EvalShowCommand;
use Modules\Ai\Evals\EvalRegistry;

/**
 * The Ai module holds what each AI feature of Oktopus shares (docs/adr/0011-ai-code-in-its-own-modules-behind-the-laravel-ai-sdk.md).
 * It starts with the evals: the commands ai:eval, ai:eval:runs and ai:eval:show, the registry where a feature
 * module registers its evals, and the tables of the stored runs.
 */
class AiServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Ai';

    protected string $moduleNameLower = 'ai';

    public function register(): void
    {
        $this->app->singleton(EvalRegistry::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));

        if ($this->app->runningInConsole()) {
            $this->commands([EvalCommand::class, EvalRunsCommand::class, EvalShowCommand::class]);
        }
    }
}
