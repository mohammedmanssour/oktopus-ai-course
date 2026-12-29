<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Prompts\RerankingPrompt;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\RankedDocument;
use Laravel\Ai\Responses\Data\RerankingUsage;
use Laravel\Ai\Responses\RerankingResponse;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\HelpArticles\FixedSizeChunker;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\HelpArticles\MarkdownChunker;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The command on the real question set, with a search that is correct each time: each help article has its own
 * direction, and each question points to the direction of its first accepted article. So the first article of each
 * block is an accepted article, and each other article has a similarity of 0. A question that accepts no article
 * points to a direction that no article has, so its block is empty.
 */
class MeasureRetrievalCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $cases;

    private int $withArticles;

    /** @var array<string, list<int>> the direction of each question */
    private array $questions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.search.min_similarity' => 0.30, 'support.articles.context.limit' => 3, 'support.articles.context.max_tokens' => 2500]);
        $directions = [];
        $slugs = [];

        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $index => $path) {
            $file = HelpArticleFile::fromPath($path);
            $slugs[$file->slug] = $direction = [...array_fill(0, $index, 0), 1];
            HelpArticle::factory()->forAudience($file->audience)->withChunk(FakeVectors::vector($direction))->create(['slug' => $file->slug]);
        }

        $cases = (new RetrievalEval)->dataset()->cases->all();

        $nowhere = [...array_fill(0, count($slugs), 0), 1];

        foreach ($cases as $case) {
            $accepted = RetrievalEval::accepted($case);
            $directions[SearchHelpArticles::normalize(RetrievalEval::question($case))] = $accepted === [] ? $nowhere : $slugs[$accepted[0]];
        }

        FakeVectors::fake($directions);
        $this->questions = $directions;
        $this->cases = count($cases);
        $this->withArticles = count(array_filter($cases, fn ($case): bool => RetrievalEval::accepted($case) !== []));
    }

    #[Test]
    public function it_prints_one_line_for_each_combination_of_the_settings_with_the_hit_rate_and_the_size_of_the_block(): void
    {
        $all = sprintf('%d/%d (100.0%%)', $this->withArticles, $this->withArticles);
        $empty = sprintf('%1$d/%1$d (100.0%%)', $this->cases - $this->withArticles);
        $passage = $this->passages();

        $this->measure(['--min' => '0.20,0.40', '--limit' => '1,3'])
            ->expectsOutputToContain(sprintf('Question set %s: %d cases. Embedding model: voyage-4.', (new RetrievalEval)->dataset()->version, $this->cases))
            ->expectsOutputToContain(sprintf('%-19s  %8s  %-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s  %12s  %6s  %8s  %7s  %-14s  %-14s  %-14s  %5s', 'Index', 'In index', 'Min similarity', 'Limit', 'Max tokens', 'hit_at_1', 'hit_at_k', 'hit_passage', 'empty', 'Block tokens', 'Chunks', 'Articles', 'Not fit', 'recall_at_5', 'recall_at_10', 'recall_at_20', 'mrr'))
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s', '0.20', 1, '2,500', $all, $all, $passage, $empty))
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s', '0.20', 3, '2,500', $all, $all, $passage, $empty))
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s', '0.40', 1, '2,500', $all, $all, $passage, $empty))
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s', '0.40', 3, '2,500', $all, $all, $passage, $empty))
            ->expectsOutputToContain('Embedding tokens: 0. Cost: $0.00000000. The configuration: minimum 0.30, limit 3, maximum 2,500 tokens.')
            ->assertSuccessful();
    }

    #[Test]
    public function a_maximum_that_holds_no_chunk_is_a_miss_for_each_case_and_counts_each_chunk_that_did_not_fit(): void
    {
        $none = sprintf('0/%d (0.0%%)', $this->withArticles);
        $empty = sprintf('%1$d/%1$d (100.0%%)', $this->cases - $this->withArticles);
        $passage = $this->passages();

        $this->measure(['--min' => '0.30', '--limit' => '1', '--max-tokens' => '1'])
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s  %12s  %6s  %8s  %7s', '0.30', 1, '1', $none, $none, $passage, $empty, '0', '0.0', '0.0', $this->withArticles))
            ->assertSuccessful();
    }

    /**
     * Each text of an article gets the direction of its article, so the search in memory finds the same articles as the
     * search in the table. The bodies are the real articles here, so a chunk can hold the passage of its question.
     */
    #[Test]
    public function a_chunk_size_makes_an_index_in_memory_with_the_audience_filter_and_writes_no_row(): void
    {
        $this->useTheRealArticles();
        $rows = HelpArticleChunk::query()->orderBy('id')->get()->toArray();
        $all = sprintf('%1$d/%1$d (100.0%%)', count((new RetrievalEval)->dataset()->inGroup('long')->all()));
        $count = fn (int $max, int $min): int => $this->chunksOfTheFiles(new MarkdownChunker($max, $min));

        $this->measure(['--min' => '0.30', '--limit' => '10', '--chunk-max' => '400', '--chunk-min' => '0,80', '--group' => 'long'])
            ->expectsOutputToContain(sprintf('%-19s  %8s  %-14s  %5s  %10s  %-15s  %-15s', 'markdown 400/0', $count(400, 0), '0.30', 10, '2,500', $all, $all))
            ->expectsOutputToContain(sprintf('%-19s  %8s  %-14s  %5s  %10s  %-15s  %-15s', 'markdown 400/80', $count(400, 80), '0.30', 10, '2,500', $all, $all))
            ->assertSuccessful();

        $this->assertLessThan($count(400, 0), $count(400, 80));
        $this->assertSame($rows, HelpArticleChunk::query()->orderBy('id')->get()->toArray());
        $this->assertSame(SearchHelpArticleChunks::class, SearchHelpArticleChunks::make()::class);
    }

    /**
     * The article of each question is the only near one here, and the limit of the block is 1. So hit_passage counts the
     * passages in the first chunk of an article, and the recall also counts the passages in its next chunks.
     */
    #[Test]
    public function the_recall_and_the_mean_reciprocal_rank_do_not_change_with_the_limit_of_the_block(): void
    {
        $this->useTheRealArticles();
        $long = (new RetrievalEval)->dataset()->inGroup('long')->all();
        $all = sprintf('%1$d/%1$d (100.0%%)', count(array_filter($long, fn ($case): bool => $case->hasExpectedValueFor('passage'))));
        $pattern = fn (int $limit): string => sprintf('/^markdown 400\/120 .* 0\.30 +%d .* (\S+ \(\S+%%\)) +(\S+ \(\S+%%\)) +(\S+ \(\S+%%\)) +(\d\.\d{3})$/m', $limit);

        Artisan::call('support:articles:measure', ['--min' => '0.30', '--limit' => '1,5', '--chunk-max' => '400', '--chunk-min' => '120', '--group' => 'long']);
        $output = Artisan::output();

        $this->assertSame(1, preg_match($pattern(1), $output, $one), $output);
        $this->assertSame(1, preg_match($pattern(5), $output, $five), $output);
        $this->assertSame(array_slice($one, 1), array_slice($five, 1));
        $this->assertSame($all, $one[3]);
        $this->assertLessThan(1.0, (float) $one[4]);
    }

    #[Test]
    public function the_fixed_chunker_is_measured_with_its_first_size(): void
    {
        $this->useTheRealArticles();

        $this->measure(['--min' => '0.30', '--limit' => '5', '--chunker' => 'fixed', '--group' => 'long'])
            ->expectsOutputToContain(sprintf('%-19s  %8s  %-14s  %5s', 'fixed 1000/200', $this->chunksOfTheFiles(new FixedSizeChunker(1000, 200)), '0.30', 5))
            ->assertSuccessful();
    }

    #[Test]
    public function a_failed_embedding_of_the_chunks_stops_the_table(): void
    {
        Embeddings::fake(fn () => throw ProviderOverloadedException::forProvider('voyageai'));

        $this->measure(['--chunk-max' => '400'])
            ->expectsOutputToContain('The embedding request of the chunks failed:')
            ->assertFailed();
    }

    #[Test]
    public function the_configuration_is_the_same_after_the_command(): void
    {
        $this->measure(['--min' => '0.20', '--limit' => '5', '--max-tokens' => '4000'])->assertSuccessful();

        $this->assertSame([0.30, 3, 2500], [config('support.articles.search.min_similarity'), config('support.articles.context.limit'), config('support.articles.context.max_tokens')]);
    }

    #[Test]
    public function the_group_option_measures_the_cases_of_one_group_and_an_unknown_group_fails(): void
    {
        $answered = count((new RetrievalEval)->dataset()->inGroup('answered')->all());

        $this->measure(['--min' => '0.30', '--limit' => '3', '--group' => 'answered'])
            ->expectsOutputToContain(sprintf(': %d cases of the group answered.', $answered))
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s', '0.30', 3, '2,500', "{$answered}/{$answered} (100.0%)", "{$answered}/{$answered} (100.0%)", $this->passages('answered'), '0/0 (-)'))
            ->assertSuccessful();

        $this->measure(['--group' => 'later'])
            ->expectsOutputToContain('The question set has no group later. The groups: answered, long, none, off, follow_up, exact, two_part, short, around.')
            ->assertFailed();
    }

    #[Test]
    public function the_command_makes_no_request_to_a_small_model_also_when_the_steps_are_on(): void
    {
        config(['support.articles.sub_questions.enabled' => true, 'support.articles.hyde.mode' => 'add']);
        SubQuestionAgent::fake()->preventStrayPrompts();
        HypotheticalAnswerAgent::fake()->preventStrayPrompts();

        $this->measure(['--group' => 'off'])->assertSuccessful()->run();

        SubQuestionAgent::assertNeverPrompted();
        HypotheticalAnswerAgent::assertNeverPrompted();
        $this->assertSame([true, 'add'], [config('support.articles.sub_questions.enabled'), config('support.articles.hyde.mode')]);
    }

    #[Test]
    public function a_question_that_accepts_no_article_scores_only_the_empty_block(): void
    {
        $none = count((new RetrievalEval)->dataset()->inGroup('none')->all());

        $this->measure(['--min' => '0.30', '--limit' => '3', '--group' => 'none'])
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s  %12s  %6s  %8s  %7s', '0.30', 3, '2,500', '0/0 (-)', '0/0 (-)', '0/0 (-)', "{$none}/{$none} (100.0%)", '0', '0.0', '0.0', 0))
            ->assertSuccessful();
    }

    #[Test]
    #[TestWith(['--min', '0.3,1.5', 'Each minimum similarity must be a number from 0 to 1.'])]
    #[TestWith(['--min', 'low', 'Each minimum similarity must be a number from 0 to 1.'])]
    #[TestWith(['--limit', '0', 'Each limit must be a whole number from 1 to 10.'])]
    #[TestWith(['--limit', '2.5', 'Each limit must be a whole number from 1 to 10.'])]
    #[TestWith(['--limit', '11', 'Each limit must be a whole number from 1 to 10.'])]
    #[TestWith(['--chunk-max', '0', 'Each maximum of a chunk must be a whole number of tokens above zero.'])]
    #[TestWith(['--chunk-min', '500', 'Each minimum of a chunk must be a whole number of tokens from 0 to the smallest maximum.'])]
    #[TestWith(['--chunker', 'words', 'The chunker is markdown or fixed, and the fixed chunker takes no --chunk-max and no --chunk-min.'])]
    #[TestWith(['--max-tokens', '-5', 'Each maximum must be a whole number of tokens above zero.'])]
    public function a_value_that_is_not_valid_fails_before_a_request(string $option, string $value, string $error): void
    {
        $this->measure([$option => $value])
            ->expectsOutputToContain($error)
            ->assertFailed();
    }

    /**
     * Gives each article its real title and body, and each text that starts with its title the direction of the article.
     * No title is the start of a different title.
     */
    private function useTheRealArticles(): void
    {
        $directions = [];

        foreach (HelpArticle::query()->with('chunks')->get() as $article) {
            $file = HelpArticleFile::fromPath(module_path('Support', HelpArticleFile::Directory."/{$article->slug}.md"));
            $article->update(['title' => $file->title, 'body' => $file->body]);
            $directions[$file->title] = $article->chunks->sole()->embedding;
        }

        $questions = $this->questions;
        Embeddings::fake(fn (EmbeddingsPrompt $prompt): array => array_map(
            fn (string $input): array => isset($questions[$input]) ? FakeVectors::vector($questions[$input]) : $directions[Str::of($input)->before("\n")->before(' > ')->value()],
            $prompt->inputs,
        ));
    }

    private function chunksOfTheFiles(Chunker $chunker): int
    {
        return array_sum(array_map(
            fn (string $path): int => count($chunker->chunk(CleanText::clean(HelpArticleFile::fromPath($path)->body))),
            File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')),
        ));
    }

    /**
     * The score of the passage: the articles of this test have a body of the factory, so no chunk holds a passage.
     */
    private function passages(?string $group = null): string
    {
        $dataset = (new RetrievalEval)->dataset();
        $cases = ($group === null ? $dataset->cases : $dataset->inGroup($group))->all();

        return sprintf('0/%d (0.0%%)', count(array_filter($cases, fn ($case): bool => $case->hasExpectedValueFor('passage'))));
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function measure(array $parameters): PendingCommand
    {
        $command = $this->artisan('support:articles:measure', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    /**
     * Each candidate gets the score 0.6, so the minimum score 0.7 gives an empty block. The scores of the second line come
     * from the cache.
     */
    #[Test]
    public function the_reranker_options_print_one_line_for_each_reranker_with_its_settings_and_its_paid_tokens(): void
    {
        $requests = 0;
        Reranking::fake(function (RerankingPrompt $prompt) use (&$requests): RerankingResponse {
            $requests++;

            return new RerankingResponse(
                array_map(fn (string $document, int $index): RankedDocument => new RankedDocument($index, $document, 0.6), $prompt->documents, array_keys($prompt->documents)),
                new RerankingUsage(1_000),
                new Meta('voyageai', $prompt->model),
            );
        });
        $cases = count((new RetrievalEval)->dataset()->inGroup('off')->all());

        $this->measure(['--reranker' => 'none,rerank-3', '--candidates' => '5', '--min-score' => '0.5,0.7', '--min' => '0.30', '--limit' => '3', '--group' => 'off'])
            ->expectsOutputToContain(sprintf('  %-13s  %10s  %9s  %13s', 'Reranker', 'Candidates', 'Min score', 'Rerank tokens'))
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s', '0.30', 3, '2,500'))
            ->expectsOutputToContain(sprintf('  %-13s  %10s  %9s  %13s', 'rerank-3', 5, '0.50', '1,000'))
            ->expectsOutputToContain(sprintf('  %-13s  %10s  %9s  %13s', 'rerank-3', 5, '0.70', '1,000'))
            ->expectsOutputToContain(sprintf('Paid reranking tokens: %s. Cost: $%.6f.', number_format($cases * 1_000), $cases * 1_000 * 0.05 / 1_000_000))
            ->assertSuccessful();

        $this->assertSame($cases, $requests);
        $this->assertSame([false, 'rerank-3', 20], [config('support.articles.rerank.enabled'), config('ai.providers.voyageai.models.reranking.default'), config('support.articles.rerank.candidates')]);
    }

    #[Test]
    #[TestWith(['--reranker', 'rerank-9', 'The reranker rerank-9 has no price in Modules/Ai/config/prices.php.'])]
    #[TestWith(['--candidates', '1', 'Each count of candidates must be a whole number from 2 to 40.'])]
    #[TestWith(['--candidates', '41', 'Each count of candidates must be a whole number from 2 to 40.'])]
    #[TestWith(['--min-score', '1.2', 'Each minimum score must be a number from 0 to 1.'])]
    public function a_reranker_option_that_is_not_valid_fails_before_a_request(string $option, string $value, string $error): void
    {
        $this->measure([$option => $value])->expectsOutputToContain($error)->assertFailed();
    }
}
