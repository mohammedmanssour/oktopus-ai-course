<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Actions\RerankTexts;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Users\Enums\Channel;

/**
 * The search of the help articles for a developer: the action of the API, with the score of each result. Use
 * --min=0 to see the scores below the minimum similarity, for example to measure the minimum again (ADR 0033). With --min,
 * the search has no reranker (ADR 0052).
 */
#[Signature('support:articles:search {question} {--app=user : The app of the search: user, driver, or admin} {--min= : The lowest similarity of a result, in place of the configuration} {--limit= : The most results}')]
#[Description('Search the help articles by meaning, as an app does, and print the similarity of each result. A question that is not in the cache makes a paid request to the embedding provider.')]
class SearchHelpArticlesCommand extends Command
{
    /** The channel of each value of --app. */
    private const array Apps = [
        'user' => Channel::UserApp,
        'driver' => Channel::DriverApp,
        'admin' => Channel::AdminPanel,
    ];

    public function handle(): int
    {
        $channel = self::Apps[(string) $this->option('app')] ?? null;

        if ($channel === null) {
            $this->error('The app must be one of: '.implode(', ', array_keys(self::Apps)).'.');

            return self::INVALID;
        }

        $started = microtime(true);

        try {
            $result = SearchHelpArticles::make()->handle($channel, HelpArticleSearchData::fromArray([
                'question' => (string) $this->argument('question'),
                'limit' => $this->option('limit') === null ? null : (int) $this->option('limit'),
                'min_similarity' => $this->option('min') === null ? null : (float) $this->option('min'),
            ]));
        } catch (HelpArticleSearchUnavailableException $exception) {
            $this->error(sprintf('%s %s', $exception->getMessage(), $exception->getPrevious()?->getPrevious()?->getMessage() ?? ''));

            return self::FAILURE;
        }

        $this->line(sprintf('Question: %s', $result->question));
        $this->line(sprintf('App: %s. Minimum similarity: %.2f. Limit: %d.', $channel->value, $result->min_similarity, $result->limit));

        if ($result->origin === ChunkSearchOrigin::Keyword) {
            $this->warn('The embedding provider failed. These articles have a word of the question. The minimum similarity was not used.');
        }

        if ($result->origin === ChunkSearchOrigin::Hybrid) {
            $this->line('The vector list and the keyword list were merged. The position comes from the two lists, and not from the similarity.');
        }

        if ($result->reranked) {
            $this->line(sprintf('Reranked with %s. Minimum score: %.2f. The minimum similarity was not used.', RerankTexts::model(), (float) config('support.articles.rerank.min_score')));
        }

        if ($result->rerank_failed) {
            $this->warn('The reranker failed. These articles have the order of the search.');
        }

        if ($result->articles === []) {
            $this->line($result->reranked ? 'No help article is at or above the minimum score.' : 'No help article is at or above the minimum similarity.');
        } else {
            $this->table(['#', ...($result->reranked ? ['Score'] : []), 'Similarity', 'Article', 'Audience'], array_map(
                fn (FoundHelpArticleData $found, int $index): array => [$index + 1, ...($result->reranked ? [sprintf('%.3f', $found->score)] : []), $found->similarity === null ? '-' : sprintf('%.3f', $found->similarity), $found->article->slug, $found->article->audience->value],
                $result->articles,
                array_keys($result->articles),
            ));
        }

        $this->line(sprintf(
            'Tokens: %d. Cost: $%.8f. Time: %d ms.',
            $result->tokens,
            $result->cost_usd,
            (int) round((microtime(true) - $started) * 1000),
        ));

        if ($result->reranked) {
            $this->line(sprintf('Reranking tokens: %s. Cost: $%.8f.', number_format($result->rerank_tokens), $result->rerank_cost_usd));
        }

        return self::SUCCESS;
    }
}
