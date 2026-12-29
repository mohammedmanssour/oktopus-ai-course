<?php

namespace Modules\Support\Tests\Unit\Evals;

use Database\Seeders\Demo\SupportRequests;
use Illuminate\Support\Facades\File;
use Modules\Ai\Evals\EvalCase;
use Modules\Support\Data\ChunkData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The question set is a dataset that a person writes, and a wrong label gives a wrong score with no error. So the
 * rules of the set are tests: each accepted article exists and the app of its case can read it, each article has a
 * question, a passage is text of its article that one chunk holds, a question of the source `demo` is a real support request of the demo data, a question of the group
 * `long` is about a long article, a question of the groups `none` and `off` accepts no article, and the term of a question
 * of the group `exact` is in its article, or in no article for a control. Each part of a message of the group `two_part`
 * has a label with the same rules, and a message of the group `short` has three words or fewer. The two parts of a question
 * of the group `around` are in two chunks of one article.
 */
class QuestionSetTest extends TestCase
{
    /**
     * An article with more words than this is a long article. The four long articles have 460 to 821 words in their
     * body, and each other article has 300 or fewer.
     */
    private const int LongArticleWords = 400;

    #[Test]
    public function each_case_has_a_known_source_group_and_app_a_question_a_note_and_only_the_keys_of_its_label(): void
    {
        foreach ($this->cases() as $case) {
            $this->assertContains($case->source, ['demo', 'edge'], $case->id);
            $this->assertContains($case->group, RetrievalEval::Groups, "{$case->id} has a group that the eval does not know.");
            $this->assertNotNull(Channel::tryFrom((string) ($case->input['channel'] ?? '')), "{$case->id} has no app of Oktopus.");
            $this->assertSame($case->group === 'follow_up' ? ['channel', 'question', 'history'] : ['channel', 'question'], array_keys($case->input), $case->id);
            $this->assertSame($case->group === 'follow_up', RetrievalEval::history($case) !== [], "{$case->id}: only a case of the group follow_up has turns before it.");
            $this->assertNotSame('', RetrievalEval::question($case), $case->id);
            $this->assertSame(match (true) {
                $case->hasExpectedValueFor('parts') => ['articles', 'parts'],
                $case->hasExpectedValueFor('passage') => ['articles', 'passage'],
                default => ['articles'],
            }, array_keys($case->expected), $case->id);
            $this->assertNotEmpty($case->note, "{$case->id} has no note: write the reason of the label.");
        }
    }

    #[Test]
    public function each_accepted_article_is_a_file_that_the_app_of_its_case_can_read(): void
    {
        $audiences = $this->audiences();

        foreach ($this->cases() as $case) {
            $accepted = RetrievalEval::accepted($case);
            $readable = HelpArticleAudience::readableIn(RetrievalEval::channel($case));

            if (in_array($case->group, RetrievalEval::GroupsWithNoArticle, true)) {
                $this->assertSame([], $accepted, "{$case->id} is in the group {$case->group}, and a question of that group accepts no article.");

                continue;
            }

            // A control, such as "Thank you." in the group follow_up, accepts no article.
            if (in_array($case->group, ['follow_up', 'exact', 'short'], true) && $accepted === []) {
                $this->assertStringStartsWith('control-', $case->id);

                continue;
            }

            $this->assertNotEmpty($accepted, "{$case->id} is in the group {$case->group} and accepts no article.");
            $this->assertSame(array_values(array_unique($accepted)), $accepted, "{$case->id} accepts one article two times.");

            foreach ($accepted as $slug) {
                $this->assertArrayHasKey($slug, $audiences, "{$case->id} accepts {$slug}, which is not a help article.");
                $this->assertContains($audiences[$slug], $readable, "{$case->id} accepts {$slug}, which the app {$case->input['channel']} cannot read.");
            }
        }
    }

    /**
     * A passage is a copy of the article, so an edit of the article that removes the text fails here, and not in a
     * score. One chunk of the current chunker must hold it: a passage that no chunk holds fails for each search.
     */
    #[Test]
    public function each_passage_is_text_of_its_one_accepted_article_and_one_chunk_holds_it(): void
    {
        $withPassage = 0;

        foreach ($this->cases() as $case) {
            $passage = RetrievalEval::passage($case);

            if ($case->hasExpectedValueFor('parts')) {
                continue;
            }

            if ($passage === []) {
                $this->assertNotCount(1, RetrievalEval::accepted($case), "{$case->id} accepts one article and has no passage.");

                continue;
            }

            $withPassage++;
            $accepted = RetrievalEval::accepted($case);
            $this->assertCount(1, $accepted, "{$case->id} has a passage, so it accepts one article.");
            $this->assertOneChunkHolds($passage, $accepted[0], $case->id);
        }

        $this->assertGreaterThanOrEqual(61, $withPassage);
    }

    /**
     * The label of a message is the list of the articles of its parts, so `hit_at_k` and `source` read the same articles as
     * `hit_parts` and `source_parts`. A control has one subject, and it has no parts.
     */
    #[Test]
    public function each_part_of_a_message_has_its_question_its_articles_and_a_passage_that_one_chunk_holds(): void
    {
        $messages = $controls = 0;

        foreach ($this->cases() as $case) {
            $parts = RetrievalEval::parts($case);
            $this->assertSame(in_array($case->group, ['two_part', 'around'], true) && ! str_starts_with($case->id, 'control-'), $parts !== [], "{$case->id}: only a message of the groups two_part and around that is not a control has parts.");

            if ($parts === []) {
                $controls += $case->group === 'two_part' ? 1 : 0;

                continue;
            }

            $messages += $case->group === 'two_part' ? 1 : 0;
            $this->assertLessThanOrEqual(3, count($parts), $case->id);
            $this->assertSame(array_values(array_unique(array_merge(...array_column($parts, 'articles')))), RetrievalEval::accepted($case), "{$case->id}: the accepted articles are not the articles of its parts.");

            foreach ($parts as $part) {
                if ($part['passage'] === []) {
                    $this->assertNotCount(1, $part['articles'], "{$case->id} has a part with one article and no passage.");

                    continue;
                }

                $this->assertCount(1, $part['articles'], "{$case->id} has a part with a passage, so the part accepts one article.");
                $this->assertOneChunkHolds($part['passage'], $part['articles'][0], $case->id);
            }
        }

        $this->assertSame([14, 2], [$messages, $controls]);
    }

    #[Test]
    public function each_help_article_is_the_accepted_article_of_a_question_in_an_app_that_can_read_it(): void
    {
        $accepted = [];

        foreach ($this->cases() as $case) {
            foreach (RetrievalEval::accepted($case) as $slug) {
                $accepted[$slug] = true;
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys($this->audiences()), array_keys($accepted))), 'An article with no question has no score: write a question that a user would ask.');
    }

    #[Test]
    public function a_question_of_the_group_long_accepts_only_long_articles(): void
    {
        $words = [];

        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $path) {
            $file = HelpArticleFile::fromPath($path);
            $words[$file->slug] = str_word_count($file->body);
        }

        $long = (new RetrievalEval)->dataset()->inGroup('long')->all();
        $this->assertGreaterThanOrEqual(10, count($long), 'The group long has fewer than ten questions.');

        foreach ($long as $case) {
            foreach (RetrievalEval::accepted($case) as $slug) {
                $this->assertGreaterThan(self::LongArticleWords, $words[$slug], "{$case->id} is in the group long and accepts {$slug}, which is not a long article.");
            }
        }

        $this->assertSame(4, count(array_filter($words, fn (int $count): bool => $count > self::LongArticleWords)), 'The count of long articles changed: check the group long.');
    }

    #[Test]
    public function the_groups_none_and_off_have_questions_of_each_app_with_a_chat_and_in_arabic(): void
    {
        $dataset = (new RetrievalEval)->dataset();
        $none = $dataset->inGroup('none')->all();
        $off = $dataset->inGroup('off')->all();

        $this->assertGreaterThanOrEqual(8, count($none), 'The group none has fewer than eight questions.');
        $this->assertGreaterThanOrEqual(4, count($off), 'The group off has fewer than four questions.');

        foreach ([$none, $off] as $cases) {
            $channels = array_map(fn (EvalCase $case): string => $case->input['channel'], $cases);

            $this->assertContains(Channel::UserApp->value, $channels);
            $this->assertContains(Channel::DriverApp->value, $channels);
            $this->assertNotEmpty(array_filter($cases, fn (EvalCase $case): bool => preg_match('/\p{Arabic}/u', $case->input['question']) === 1));
        }
    }

    /**
     * The exact term of a case is a code (a word with an underscore) or a text between quotation marks. Two cases have a
     * term with no mark, so code cannot see it. One case has a code with a wrong letter, and no article has that text.
     */
    #[Test]
    public function an_exact_term_is_in_its_accepted_article_and_the_term_of_a_control_is_in_no_article_of_its_app(): void
    {
        $audiences = $this->audiences();
        $withoutTerm = [];
        $controls = 0;

        foreach ((new RetrievalEval)->dataset()->inGroup('exact')->all() as $case) {
            if (preg_match('/"([^"]+)"|\b([a-z]+(?:_[a-z]+)+)\b/', RetrievalEval::question($case), $match) !== 1) {
                $withoutTerm[] = $case->id;

                continue;
            }

            $term = end($match);
            $readable = HelpArticleAudience::readableIn(RetrievalEval::channel($case));
            $withTerm = array_keys(array_filter($audiences, fn (HelpArticleAudience $audience, string $slug): bool => in_array($audience, $readable, true) && str_contains($this->body($slug), $term), ARRAY_FILTER_USE_BOTH));

            if ($case->id === 'exact-wrong-letter') {
                $this->assertSame([], $withTerm);

                continue;
            }

            $this->assertSame(RetrievalEval::accepted($case), $withTerm, "{$case->id}: the articles that the app can read with the term {$term} are not the accepted articles.");
            $controls += $withTerm === [] ? 1 : 0;
        }

        $this->assertSame(['exact-provider-unavailable', 'exact-code-with-spaces'], $withoutTerm);
        $this->assertSame(2, $controls);
    }

    /**
     * With the two passages in one chunk, a question measures nothing: each block with the chunk is complete.
     */
    #[Test]
    public function the_two_parts_of_a_question_of_the_group_around_are_in_two_chunks_of_one_article(): void
    {
        $around = (new RetrievalEval)->dataset()->inGroup('around')->all();
        $this->assertCount(8, $around);

        foreach ($around as $case) {
            $parts = RetrievalEval::parts($case);
            $this->assertCount(1, RetrievalEval::accepted($case), $case->id);
            $this->assertCount(2, $parts, $case->id);
            $texts = array_merge(...array_column($parts, 'passage'));

            $this->assertFalse(
                array_any(app(Chunker::class)->chunk(CleanText::clean($this->body(RetrievalEval::accepted($case)[0]))), fn (ChunkData $chunk): bool => array_all($texts, fn (string $text): bool => str_contains($chunk->content, $text))),
                "{$case->id}: one chunk has the two parts.",
            );
        }
    }

    /**
     * The control "promo" and the control "5 stars" show a technique that finds text for each message.
     */
    #[Test]
    public function a_message_of_the_group_short_has_three_words_or_fewer_and_two_of_them_are_controls(): void
    {
        $short = (new RetrievalEval)->dataset()->inGroup('short')->all();

        foreach ($short as $case) {
            $this->assertLessThanOrEqual(3, count(explode(' ', RetrievalEval::question($case))), $case->id);
        }

        $controls = array_filter($short, fn (EvalCase $case): bool => RetrievalEval::accepted($case) === []);
        $this->assertSame([12, 2], [count($short), count($controls)]);
    }

    #[Test]
    public function a_question_of_the_demo_data_is_the_text_of_a_demo_support_request_in_its_app(): void
    {
        $requests = array_map(fn (array $request): string => $request[1]->value.' '.$request[4], SupportRequests::all());

        foreach ($this->cases() as $case) {
            if ($case->source === 'demo') {
                $this->assertContains($case->input['channel'].' '.$case->input['question'], $requests, "{$case->id} has the source demo, and no demo support request has its text in its app.");
            }
        }
    }

    #[Test]
    public function the_set_has_questions_of_each_app_in_arabic_and_questions_whose_nearest_article_is_an_admin_policy(): void
    {
        $cases = $this->cases();
        $channels = array_map(fn (EvalCase $case): string => $case->input['channel'], $cases);

        foreach (Channel::cases() as $channel) {
            $this->assertContains($channel->value, $channels, "No question is from the app {$channel->value}.");
        }

        $this->assertGreaterThanOrEqual(3, count(array_filter($cases, fn (EvalCase $case): bool => preg_match('/\p{Arabic}/u', $case->input['question']) === 1)), 'The set has fewer than three questions in Arabic.');
        $this->assertGreaterThanOrEqual(3, count(array_filter($cases, fn (EvalCase $case): bool => str_starts_with($case->id, 'user-'))), 'The set has fewer than three questions of the user app whose nearest article is an admin policy.');
        $this->assertGreaterThanOrEqual(10, count(array_filter($cases, fn (EvalCase $case): bool => $case->source === 'demo')), 'The set has fewer than ten questions of the demo data.');
    }

    /**
     * @return list<EvalCase>
     */
    private function cases(): array
    {
        return array_values((new RetrievalEval)->dataset()->cases->all());
    }

    /**
     * @param  list<string>  $passage
     */
    private function assertOneChunkHolds(array $passage, string $slug, string $id): void
    {
        $body = $this->body($slug);

        foreach ($passage as $text) {
            $this->assertStringContainsString($text, $body, "{$id} has a text that {$slug} does not hold.");
        }

        $this->assertTrue(
            array_any(app(Chunker::class)->chunk(CleanText::clean($body)), fn (ChunkData $chunk): bool => array_all($passage, fn (string $text): bool => str_contains($chunk->content, $text))),
            "No chunk of {$slug} holds the passage of {$id}.",
        );
    }

    private function body(string $slug): string
    {
        return HelpArticleFile::fromPath(module_path('Support', HelpArticleFile::Directory."/{$slug}.md"))->body;
    }

    /**
     * The audience of each help article file, by slug.
     *
     * @return array<string, HelpArticleAudience>
     */
    private function audiences(): array
    {
        $audiences = [];

        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $path) {
            $file = HelpArticleFile::fromPath($path);
            $audiences[$file->slug] = $file->audience;
        }

        return $audiences;
    }
}
