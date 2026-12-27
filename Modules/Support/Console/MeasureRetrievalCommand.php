<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Evals\FieldScore;
use Modules\Ai\Evals\Metric;
use Modules\Ai\Evals\RunSummary;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\Pricing;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\Evals\SearchChunksInMemory;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\HelpArticles\MarkdownChunker;
use Modules\Support\Models\HelpArticleChunk;

/**
 * Measures the question set with each combination of three settings of the retrieval (ADR 0036): the minimum
 * similarity, the limit of the block, and its maximum tokens. For each combination, it runs each case of the eval
 * `retrieval` and prints one line: the hit rate at 1 and at k, the hit rate of the passage (ADR 0038), the share of the
 * questions with no article that get an empty block, the mean size of the block, the mean count of its chunks and of
 * their articles, and the chunks that did not fit. The limit counts chunks (ADR 0037). The table is where the settings
 * come from: select the values, set them in the configuration, and run ai:eval retrieval to store the score of the
 * selection.
 *
 * The columns of the recall and of the mean reciprocal rank (ADR 0049) read the position of the passage in the search,
 * before the limit of the block. So they change with the minimum similarity and with the chunks, and not with the limit.
 *
 * The columns hit_at_k and empty pull the minimum similarity in two directions. A low minimum puts the correct
 * article in more blocks, and it also puts a near article in the block of a question that no article answers.
 *
 * With --chunk-max, --chunk-min, or --chunker, the command measures a chunk size (ADR 0039). For each pair of a maximum
 * and a minimum, it divides the articles again and embeds the chunks into an index in memory (SearchChunksInMemory). The
 * column "Index" names the chunker, and "In index" counts its chunks. Without these options, the index is the table that
 * the assistant reads.
 *
 * The command writes no row, and it changes the configuration only for its own process. Each question makes one
 * embedding request at most: the first combination embeds it, and each other combination reads its vector from the
 * cache. So a table of nine combinations costs one run of the eval. Each index in memory costs one embedding of all
 * articles more.
 */
#[Signature('support:articles:measure
    {--min=0.20,0.30,0.40 : The minimum similarities to measure, separated by commas}
    {--limit=3,5,8 : The most chunks of the block to measure, separated by commas}
    {--max-tokens= : The most estimated tokens of the block to measure, separated by commas. Without it: the value of the configuration}
    {--chunk-max= : The most estimated tokens of a chunk to measure, separated by commas. Without it: the value of the configuration}
    {--chunk-min= : The fewest estimated tokens of a chunk to measure, separated by commas. Without it: the value of the configuration}
    {--chunker= : markdown, or fixed for chunks of 1,000 characters with an overlap of 200. Without it, and without a chunk size: the chunks in the table}
    {--group= : Only the cases of this group of the question set}')]
#[Description('Measure the retrieval of the help articles on the question set, with each combination of the settings: the hit rate at 1 and at k, the hit rate of the passage, and the size of the block. A question that is not in the cache makes a paid request to the embedding provider, and each chunk size embeds all articles.')]
class MeasureRetrievalCommand extends Command
{
    private const string Row = '%-19s  %8s  %-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s  %12s  %6s  %8s  %7s  %-14s  %-14s  %-14s  %5s';

    public function handle(Pricing $pricing, EvalRunner $runner): int
    {
        $maxLimit = (int) config('support.articles.search.max_limit');
        $minimums = $this->numbers('min', fn (float $value): bool => $value >= 0 && $value <= 1, 'Each minimum similarity must be a number from 0 to 1.');
        $limits = $minimums === null ? null : $this->numbers('limit', fn (float $value): bool => $value >= 1 && $value <= $maxLimit && floor($value) === $value, sprintf('Each limit must be a whole number from 1 to %d.', $maxLimit));
        $maxima = match (true) {
            $limits === null => null,
            $this->option('max-tokens') === null => [(float) config('support.articles.context.max_tokens')],
            default => $this->numbers('max-tokens', fn (float $value): bool => $value >= 1 && floor($value) === $value, 'Each maximum must be a whole number of tokens above zero.'),
        };

        $chunkers = $maxima === null ? null : $this->chunkers();

        if ($minimums === null || $limits === null || $maxima === null || $chunkers === null) {
            return self::INVALID;
        }

        $eval = new RetrievalEval;
        $dataset = $eval->dataset();
        $group = $this->option('group');
        $cases = ($group === null ? $dataset->cases : $dataset->inGroup((string) $group))->all();

        if ($cases === []) {
            $this->error(sprintf('The question set has no group %s. The groups: %s.', $group, implode(', ', $dataset->groups())));

            return self::INVALID;
        }

        $settings = config()->get('support.articles');
        $tokens = 0;

        $this->line(sprintf(
            'Question set %s: %d cases%s. Embedding model: %s.',
            $dataset->version,
            count($cases),
            $group === null ? '' : sprintf(' of the group %s', $group),
            EmbedTexts::model(),
        ));
        $this->line(sprintf(self::Row, 'Index', 'In index', 'Min similarity', 'Limit', 'Max tokens', 'hit_at_1', 'hit_at_k', 'hit_passage', 'empty', 'Block tokens', 'Chunks', 'Articles', 'Not fit', ...array_map(fn (Metric $metric): string => $metric->name, $eval->metrics([]))));

        try {
            foreach ($chunkers as $name => $chunker) {
                [$inIndex, $embedded] = $this->useIndexOf($chunker);
                $tokens += $embedded;

                foreach ($minimums as $minimum) {
                    foreach ($limits as $limit) {
                        foreach ($maxima as $maximum) {
                            config([
                                'support.articles.search.min_similarity' => $minimum,
                                'support.articles.context.limit' => (int) $limit,
                                'support.articles.context.max_tokens' => (int) $maximum,
                            ]);

                            $results = array_map(fn (EvalCase $case): CaseResult => $runner->runCase($eval, $case, $eval->model(null)), $cases);
                            $tokens += array_sum(array_map(fn (CaseResult $result): int => $result->output->inputTokens, $results));
                            $error = array_values(array_filter($results, fn (CaseResult $result): bool => $result->output->error !== null))[0] ?? null;

                            if ($error !== null) {
                                $this->error(sprintf('%s: %s The table stops here.', $error->case->id, $error->output->error));

                                return self::FAILURE;
                            }

                            $this->line($this->row($eval, $name, $inIndex, $minimum, (int) $limit, (int) $maximum, new RunSummary($eval->scorers(), $results)));
                        }
                    }
                }
            }
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            $this->error(sprintf('The embedding request of the chunks failed: %s The table stops here.', $exception->getPrevious()?->getMessage() ?? $exception->getMessage()));

            return self::FAILURE;
        } finally {
            config(['support.articles' => $settings]);
            $this->laravel->offsetUnset(SearchHelpArticleChunks::class);
        }

        $this->line(sprintf(
            'Embedding tokens: %d. Cost: $%.8f. The configuration: minimum %.2f, limit %d, maximum %s tokens.',
            $tokens,
            $pricing->embeddingCost(EmbedTexts::model(), $tokens),
            (float) config('support.articles.search.min_similarity'),
            (int) config('support.articles.context.limit'),
            number_format((int) config('support.articles.context.max_tokens')),
        ));

        return self::SUCCESS;
    }

    /**
     * One line of the table: the index and the count of its chunks, the scores of the four fields, the mean estimated tokens of the block, the mean count
     * of its chunks and of the articles that they came from, the sum of the chunks that did not fit, and the metrics.
     */
    private function row(RetrievalEval $eval, string $index, int $inIndex, float $minimum, int $limit, int $maximum, RunSummary $summary): string
    {
        $scores = $summary->fieldScores()->keyBy('field');
        $blocks = array_map(fn (CaseResult $result): array => $result->output->value ?? [], $summary->results->all());
        $count = max(1, count($blocks));

        return sprintf(
            self::Row,
            $index,
            number_format($inIndex),
            number_format($minimum, 2),
            $limit,
            number_format($maximum),
            $this->score($scores['hit_at_1']),
            $this->score($scores['hit_at_k']),
            $this->score($scores['hit_passage']),
            $this->score($scores['empty']),
            number_format(array_sum(array_map(fn (array $block): int => (int) ($block['block_tokens'] ?? 0), $blocks)) / $count),
            number_format(array_sum(array_map(fn (array $block): int => count($block['block'] ?? []), $blocks)) / $count, 1),
            number_format(array_sum(array_map(fn (array $block): int => count(array_unique(array_column($block['block'] ?? [], 'slug'))), $blocks)) / $count, 1),
            array_sum(array_map(fn (array $block): int => (int) ($block['not_fit'] ?? 0), $blocks)),
            ...array_map(fn (Metric $metric): string => $metric->text(), $eval->metrics(array_values($blocks))),
        );
    }

    /**
     * The chunkers to measure, by the name of their index in the table. A null is the index of the table
     * `help_article_chunks`. The result is null, with an error, when an option is not valid.
     *
     * @return ?array<string, ?Chunker>
     */
    private function chunkers(): ?array
    {
        $chunker = $this->option('chunker');
        $hasSize = $this->option('chunk-max') !== null || $this->option('chunk-min') !== null;

        if (! in_array($chunker, [null, 'markdown', 'fixed'], true) || ($chunker === 'fixed' && $hasSize)) {
            $this->error('The chunker is markdown or fixed, and the fixed chunker takes no --chunk-max and no --chunk-min.');

            return null;
        }

        if ($chunker === 'fixed') {
            return ['fixed 1000/200' => new FixedSizeChunker(1000, 200)];
        }

        if ($chunker === null && ! $hasSize) {
            return ['table' => null];
        }

        $maxima = $this->option('chunk-max') === null
            ? [(float) config('support.articles.chunks.max_tokens')]
            : $this->numbers('chunk-max', fn (float $value): bool => $value >= 1 && floor($value) === $value, 'Each maximum of a chunk must be a whole number of tokens above zero.');
        $minima = match (true) {
            $maxima === null => null,
            $this->option('chunk-min') === null => [min((float) config('support.articles.chunks.min_tokens'), ...$maxima)],
            default => $this->numbers('chunk-min', fn (float $value): bool => $value >= 0 && $value <= min($maxima) && floor($value) === $value, 'Each minimum of a chunk must be a whole number of tokens from 0 to the smallest maximum.'),
        };

        if ($maxima === null || $minima === null) {
            return null;
        }

        $chunkers = [];

        foreach ($maxima as $maximum) {
            foreach ($minima as $minimum) {
                $chunkers[sprintf('markdown %d/%d', $maximum, $minimum)] = new MarkdownChunker((int) $maximum, (int) $minimum);
            }
        }

        return $chunkers;
    }

    /**
     * Makes each search of this process read the index of the chunker, and gives the count of its chunks and the
     * tokens that their vectors cost.
     *
     * @return array{int, int}
     */
    private function useIndexOf(?Chunker $chunker): array
    {
        if ($chunker === null) {
            return [HelpArticleChunk::query()->searchable()->count(), 0];
        }

        $index = SearchChunksInMemory::of($chunker);
        $this->laravel->instance(SearchHelpArticleChunks::class, $index);

        return [count($index->chunks), $index->tokens];
    }

    /**
     * "58/66 (87.9%)", and "-" for the share when no case scores the field.
     */
    private function score(FieldScore $score): string
    {
        $share = $score->share();

        return sprintf('%d/%d (%s)', $score->correct, $score->scored, $share === null ? '-' : number_format($share * 100, 1).'%');
    }

    /**
     * The numbers of a list option, or null with an error when one of them is not valid.
     *
     * @param  callable(float): bool  $valid
     * @return ?non-empty-list<float>
     */
    private function numbers(string $option, callable $valid, string $error): ?array
    {
        $option = $this->option($option);
        $values = array_map(trim(...), explode(',', is_string($option) ? $option : ''));

        foreach ($values as $value) {
            if (! is_numeric($value) || ! $valid((float) $value)) {
                $this->error($error);

                return null;
            }
        }

        return array_map(floatval(...), $values);
    }
}
