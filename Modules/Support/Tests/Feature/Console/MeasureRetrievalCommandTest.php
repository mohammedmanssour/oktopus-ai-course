<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Tests\Support\FakeVectors;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Models\HelpArticle;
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
            ->expectsOutputToContain(sprintf('%-14s  %5s  %10s  %-15s  %-15s  %-15s  %-15s  %12s  %6s  %8s  %7s', 'Min similarity', 'Limit', 'Max tokens', 'hit_at_1', 'hit_at_k', 'hit_passage', 'empty', 'Block tokens', 'Chunks', 'Articles', 'Not fit'))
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
            ->expectsOutputToContain('The question set has no group later. The groups: answered, long, none, off.')
            ->assertFailed();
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
    #[TestWith(['--max-tokens', '-5', 'Each maximum must be a whole number of tokens above zero.'])]
    public function a_value_that_is_not_valid_fails_before_a_request(string $option, string $value, string $error): void
    {
        $this->measure([$option => $value])
            ->expectsOutputToContain($error)
            ->assertFailed();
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
}
