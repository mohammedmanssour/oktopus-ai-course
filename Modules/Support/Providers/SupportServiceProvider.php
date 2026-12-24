<?php

namespace Modules\Support\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Contracts\ConversationStore;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Support\Console\ConversationCommand;
use Modules\Support\Console\DraftSetCommand;
use Modules\Support\Console\HelpArticleChunksCommand;
use Modules\Support\Console\HelpArticlesStatusCommand;
use Modules\Support\Console\ImportHelpArticlesCommand;
use Modules\Support\Console\IngestHelpArticlesCommand;
use Modules\Support\Console\MeasureRetrievalCommand;
use Modules\Support\Console\PruneConversationsCommand;
use Modules\Support\Console\SearchHelpArticlesCommand;
use Modules\Support\Console\TriageCommand;
use Modules\Support\Conversations\SupportConversationStore;
use Modules\Support\Evals\AnswersEval;
use Modules\Support\Evals\AssistantEval;
use Modules\Support\Evals\ConversationEval;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\Evals\TriageEval;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\MarkdownChunker;
use Modules\Support\Jobs\IngestHelpArticleJob;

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
        $this->limitConversationReads();
        $this->limitSupportRequests();
        $this->limitDrafts();
        $this->limitTriages();
        $this->limitArticleSearches();
        $this->limitArticleIngestions();

        if ($this->app->runningInConsole()) {
            $this->commands([ConversationCommand::class, DraftSetCommand::class, HelpArticleChunksCommand::class, HelpArticlesStatusCommand::class, ImportHelpArticlesCommand::class, IngestHelpArticlesCommand::class, MeasureRetrievalCommand::class, PruneConversationsCommand::class, SearchHelpArticlesCommand::class, TriageCommand::class]);
            $this->app->make(EvalRegistry::class)->register(TriageEval::class);
            $this->app->make(EvalRegistry::class)->register(AssistantEval::class);
            $this->app->make(EvalRegistry::class)->register(ConversationEval::class);
            $this->app->make(EvalRegistry::class)->register(AnswersEval::class);
            $this->app->make(EvalRegistry::class)->register(RetrievalEval::class);
        }
    }

    public function register(): void
    {
        $this->app->register(EventServiceProvider::class);
        $this->app->register(RouteServiceProvider::class);

        // The SDK writes each turn through this store, and Oktopus reads the history with it (ADR 0026).
        $this->app->singleton(ConversationStore::class, fn (): SupportConversationStore => new SupportConversationStore(config('ai.conversations.connection')));
        $this->app->alias(ConversationStore::class, SupportConversationStore::class);

        // The chunker of the help articles (ADR 0038). IngestHelpArticle and the retrieval eval get it from here.
        $this->app->bind(Chunker::class, fn (): MarkdownChunker => new MarkdownChunker(
            (int) config('support.articles.chunks.max_tokens'),
            (int) config('support.articles.chunks.min_tokens'),
        ));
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

    /**
     * One user reads the stored conversations `support.conversations.rate_limit_per_hour` times an hour at most:
     * the list, a transcript, and a deletion. The reads cost no tokens, but each one reads the database, and the page
     * polls the transcript while a run is in progress. The two apps share the limit.
     */
    private function limitConversationReads(): void
    {
        RateLimiter::for('support-conversations', fn (Request $request): Limit => Limit::perHour(
            (int) config('support.conversations.rate_limit_per_hour'),
        )->by((string) $request->user()?->getAuthIdentifier()));
    }

    /**
     * One user sends `support.requests.rate_limit_per_hour` support requests an hour at most. The user app and
     * the driver app share the limit: the key is the user, so a driver does not get two limits.
     */
    private function limitSupportRequests(): void
    {
        RateLimiter::for('support-requests', fn (Request $request): Limit => Limit::perHour(
            (int) config('support.requests.rate_limit_per_hour'),
        )->by((string) $request->user()?->getAuthIdentifier()));
    }

    /**
     * One admin asks for `support.drafts.rate_limit_per_hour` draft answers an hour at most. It is the one
     * limit on the cost of the draft answers: they use no token budget of a user.
     */
    private function limitDrafts(): void
    {
        RateLimiter::for('support-drafts', fn (Request $request): Limit => Limit::perHour(
            (int) config('support.drafts.rate_limit_per_hour'),
        )->by((string) $request->user()?->getAuthIdentifier()));
    }

    /**
     * One admin asks for `support.triage.rate_limit_per_hour` triages an hour at most, through the API.
     */
    private function limitTriages(): void
    {
        RateLimiter::for('support-triages', fn (Request $request): Limit => Limit::perHour(
            (int) config('support.triage.rate_limit_per_hour'),
        )->by((string) $request->user()?->getAuthIdentifier()));
    }

    /**
     * One user searches the help articles `support.articles.search.rate_limit_per_hour` times an hour at most, in
     * the three apps together. Each search that is not in the cache is a request to the embedding model.
     */
    private function limitArticleSearches(): void
    {
        RateLimiter::for('support-article-searches', fn (Request $request): Limit => Limit::perHour(
            (int) config('support.articles.search.rate_limit_per_hour'),
        )->by((string) $request->user()?->getAuthIdentifier()));
    }

    /**
     * `support.articles.chunks.requests_per_minute` ingestion jobs start in one minute at most, on all workers
     * together (IngestHelpArticleJob). The limit has no key of a user: the account of the embedding provider is
     * one for Oktopus.
     */
    private function limitArticleIngestions(): void
    {
        RateLimiter::for(IngestHelpArticleJob::RateLimit, fn (): Limit => Limit::perMinute(
            (int) config('support.articles.chunks.requests_per_minute'),
        ));
    }
}
