<?php

namespace Modules\Ai\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\EmbeddingsFailed;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\GeneratingEmbeddings;
use Laravel\Ai\Events\Reranked;
use Laravel\Ai\Events\Reranking;
use Laravel\Ai\Events\RerankingFailed;
use Modules\Ai\Console\ContextConversationCommand;
use Modules\Ai\Console\ContextRunsCommand;
use Modules\Ai\Console\ContextShowCommand;
use Modules\Ai\Console\EvalCommand;
use Modules\Ai\Console\EvalCompareCommand;
use Modules\Ai\Console\EvalRunsCommand;
use Modules\Ai\Console\EvalShowCommand;
use Modules\Ai\Console\SimilarityCommand;
use Modules\Ai\Context\CompactedSteps;
use Modules\Ai\Context\LimitedRuns;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Listeners\LogEmbeddingRequests;
use Modules\Ai\Listeners\LogRerankingRequests;
use Modules\Ai\Support\Pricing;

/**
 * The Ai module holds what each AI feature of Oktopus shares (docs/adr/0011-ai-code-in-its-own-modules-behind-the-laravel-ai-sdk.md).
 * It starts with the evals: the commands ai:eval, ai:eval:runs, ai:eval:show and ai:eval:compare, the registry where
 * a feature module registers its evals, the tables of the stored runs, and the price table of the models
 * (config/prices.php).
 *
 * It has the context inspector (ADR 0018): the middleware InspectContext that each agent has last, the table
 * context_steps, and the commands ai:context:runs, ai:context:show and ai:context:conversation
 * (config/inspector.php).
 *
 * It has the parts of the context limit that each agent can use (ADR 0022): the estimate of the tokens of a step
 * before the request (ContextEstimate), and the middleware LimitContext that ends a run above the limit.
 *
 * It has the embeddings (ADR 0031): the action EmbedTexts that makes each embedding of Oktopus, a log line for each
 * embedding request (LogEmbeddingRequests), and the command ai:similarity.
 *
 * It has the reranker (ADR 0052): the action RerankTexts that makes each reranking of Oktopus, and a log line for each
 * reranking request (LogRerankingRequests).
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
        $this->app->scoped(LimitedRuns::class);
        $this->app->scoped(CompactedSteps::class);
        $this->app->scoped(LogEmbeddingRequests::class);
        $this->app->scoped(LogRerankingRequests::class);
        $this->app->bind(Pricing::class, fn (): Pricing => new Pricing((array) config('prices.models'), (array) config('prices.embedding_models'), (array) config('prices.reranking_models')));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(module_path($this->moduleName, 'database/migrations'));

        Event::listen(GeneratingEmbeddings::class, [LogEmbeddingRequests::class, 'started']);
        Event::listen(EmbeddingsGenerated::class, [LogEmbeddingRequests::class, 'generated']);
        Event::listen(EmbeddingsFailed::class, [LogEmbeddingRequests::class, 'failed']);
        Event::listen(Reranking::class, [LogRerankingRequests::class, 'started']);
        Event::listen(Reranked::class, [LogRerankingRequests::class, 'reranked']);
        Event::listen(RerankingFailed::class, [LogRerankingRequests::class, 'failed']);

        if ($this->app->runningInConsole()) {
            $this->commands([
                EvalCommand::class,
                EvalRunsCommand::class,
                EvalShowCommand::class,
                EvalCompareCommand::class,
                ContextRunsCommand::class,
                ContextShowCommand::class,
                ContextConversationCommand::class,
                SimilarityCommand::class,
            ]);
        }
    }
}
