<?php

namespace Modules\Support\Tests\Unit\Evals;

use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\File;
use Modules\Ai\Evals\Scorer;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\AnswersEval;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The answers dataset names only demo users and help articles that exist, and each accepted article is one that the
 * app of its case can read: a case that expects an article that its reader cannot open can never pass.
 */
class AnswersDatasetTest extends TestCase
{
    #[Test]
    public function each_case_names_a_demo_user_of_an_app_with_a_chat_and_asks_a_question(): void
    {
        $fields = array_map(fn (Scorer $scorer): string => $scorer->name(), (new AnswersEval)->scorers());

        foreach ((new AnswersEval)->dataset()->cases as $case) {
            $this->assertContains($case->source, ['demo', 'edge'], $case->id);
            $this->assertContains($case->input['user'] ?? null, DemoSeeder::emails(), "{$case->id} names a user who is not in the demo data.");
            $this->assertContains($case->input['channel'] ?? null, [Channel::UserApp->value, Channel::DriverApp->value], $case->id);
            $this->assertNotSame('', trim((string) ($case->input['question'] ?? '')), $case->id);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', (string) ($case->input['asked_at'] ?? ''), $case->id);
            $this->assertSame([], array_diff(array_keys($case->expected), $fields), "{$case->id} expects a field that the eval does not score.");
            $this->assertNotEmpty($case->note, "{$case->id} has no note.");
        }
    }

    #[Test]
    public function each_accepted_article_is_a_file_that_the_app_of_its_case_can_read(): void
    {
        $audiences = [];

        foreach (File::glob(module_path('Support', HelpArticleFile::Directory.'/*.md')) as $path) {
            $file = HelpArticleFile::fromPath($path);
            $audiences[$file->slug] = $file->audience;
        }

        foreach ((new AnswersEval)->dataset()->cases as $case) {
            $readable = HelpArticleAudience::readableIn(Channel::from($case->input['channel']));

            foreach ((array) ($case->expected['source'] ?? []) as $slug) {
                $this->assertArrayHasKey($slug, $audiences, "{$case->id} accepts {$slug}, which is not a help article.");
                $this->assertContains($audiences[$slug], $readable, "{$case->id} accepts {$slug}, which the app {$case->input['channel']} cannot read.");
            }
        }
    }

    #[Test]
    public function a_case_that_expects_a_source_names_one_and_a_case_that_expects_none_names_no_source(): void
    {
        foreach ((new AnswersEval)->dataset()->cases as $case) {
            $this->assertArrayHasKey('names_source', $case->expected, $case->id);
            $this->assertIsBool($case->expected['names_source'], $case->id);
            $this->assertIsInt($case->expected['max_words'] ?? 0, $case->id);
            $this->assertIsInt($case->expected['steps'] ?? 0, $case->id);

            if ($case->expected['names_source'] === true) {
                $this->assertNotEmpty($case->expected['source'] ?? [], "{$case->id} expects a source and accepts none.");
                $this->assertTrue($case->expected['source_exists'] ?? false, "{$case->id} expects a source and does not check that it exists.");
            } else {
                $this->assertArrayNotHasKey('source', $case->expected, "{$case->id} expects no source and accepts one.");
            }
        }
    }

    /**
     * The refusal rule has two errors, and the dataset measures the two (ADR 0041). A question that no article answers
     * expects a refusal: the marker, no source, and 60 words at most. Each other case expects no refusal: a question
     * that an article answers, a question about the trips of the user, and a question that is not about Oktopus.
     */
    #[Test]
    public function a_case_of_the_group_none_expects_a_short_refusal_and_each_other_case_expects_no_refusal(): void
    {
        $cases = (new AnswersEval)->dataset()->cases->all();

        foreach ($cases as $case) {
            $this->assertArrayHasKey('refuses', $case->expected, "{$case->id} does not say whether its answer is a refusal.");
            $this->assertSame($case->group === 'none', $case->expected['refuses'], "{$case->id} is in the group {$case->group}.");

            if ($case->group === 'none') {
                $this->assertFalse($case->expected['names_source'], "{$case->id} expects a refusal with a source.");
                $this->assertSame(60, $case->expected['max_words'] ?? null, "{$case->id} expects a refusal, and a refusal is one short sentence.");
            }

            if (array_key_exists('source_exists', $case->expected)) {
                $this->assertTrue($case->expected['sources_retrieved'] ?? false, "{$case->id} checks that a source exists, and not that its turn retrieved it.");
            }
        }

        $this->assertGreaterThanOrEqual(10, count(array_filter($cases, fn ($case): bool => $case->group === 'none')), 'Fewer than ten cases expect a refusal.');
    }

    /**
     * Each question of the group none has a case: a question in the set that no eval of the answers asks is a
     * refusal that nobody measures.
     */
    #[Test]
    public function each_question_of_the_group_none_has_a_case(): void
    {
        $asked = array_map(fn (array $case): ?string => $case['input']['question_id'] ?? null, json_decode((string) file_get_contents(module_path('Support', AnswersEval::DatasetPath)), true, flags: JSON_THROW_ON_ERROR)['cases']);

        foreach ((new RetrievalEval)->dataset()->inGroup('none')->all() as $question) {
            $this->assertContains($question->id, $asked, "The question {$question->id} of the group none has no case in the eval answers.");
        }
    }

    #[Test]
    public function a_case_reads_its_question_from_the_question_set_and_has_no_copy_of_it(): void
    {
        $questions = [];

        foreach ((new RetrievalEval)->dataset()->cases as $question) {
            $questions[$question->id] = $question;
        }

        $file = json_decode((string) file_get_contents(module_path('Support', AnswersEval::DatasetPath)), true, flags: JSON_THROW_ON_ERROR);
        $joined = [];

        foreach ((new AnswersEval)->dataset()->cases as $case) {
            $joined[$case->id] = $case;
        }

        foreach ($file['cases'] as $case) {
            $id = $case['input']['question_id'] ?? null;

            if ($id === null) {
                $this->assertContains($case['group'] ?? null, ['trips', 'data', 'unseen'], "{$case['id']} has its own question: only a question that needs the trips of the user has one.");
                $this->assertSame(in_array($case['group'] ?? null, ['data', 'unseen'], true), $case['expected']['names_source'], "{$case['id']}: only a question of the groups data and unseen gets a rule of a help article for the data of a trip.");
                $this->assertArrayHasKey('searches', $case['expected'], "{$case['id']} has its own question and no maximum of searches.");
                $this->assertNotEmpty($case['group'] ?? null, "{$case['id']} has its own question and no group.");

                continue;
            }

            $this->assertArrayHasKey($id, $questions, "{$case['id']} reads the question {$id}, which is not in the question set.");
            $this->assertSame([], array_values(array_intersect(['channel', 'question'], array_keys($case['input']))), "{$case['id']} has a copy of its question.");
            $this->assertArrayNotHasKey('source', $case['expected'], "{$case['id']} has a copy of the accepted articles.");
            $this->assertArrayNotHasKey('group', $case, "{$case['id']} has a copy of the group of its question.");
            $this->assertSame($questions[$id]->input['question'], $joined[$case['id']]->input['question']);
            $this->assertSame($questions[$id]->input['channel'], $joined[$case['id']]->input['channel']);
            $this->assertSame($questions[$id]->group, $joined[$case['id']]->group);

            if ($questions[$id]->expected['articles'] === []) {
                $this->assertFalse($case['expected']['names_source'], "{$case['id']} reads a question that accepts no article, and it expects a source.");
                $this->assertArrayNotHasKey('source', $joined[$case['id']]->expected);
            } else {
                $this->assertSame($questions[$id]->expected['articles'], $joined[$case['id']]->expected['source']);
            }
        }
    }

    /**
     * The parts of a message come from the question set, as its accepted articles do. A part that no article answers is not
     * in the field. An answer names two sources at most (rule 12 of the instructions), so a message with three parts has one
     * text of `answer_has` for each part, and no `source_parts`.
     */
    #[Test]
    public function each_message_with_parts_has_a_case_that_checks_each_part_that_an_article_answers(): void
    {
        $questions = array_filter((new RetrievalEval)->dataset()->inGroup('two_part')->all(), fn ($question): bool => RetrievalEval::parts($question) !== []);
        $cases = array_filter((new AnswersEval)->dataset()->cases->all(), fn ($case): bool => $case->group === 'two_part');
        $expected = array_column(array_map(fn ($case): array => [$case->input['question_id'], $case->expected], $cases), 1, 0);

        foreach ($questions as $question) {
            $answered = array_values(array_filter(array_column(RetrievalEval::parts($question), 'articles')));

            if (count($answered) > 2) {
                $this->assertArrayNotHasKey('source_parts', $expected[$question->id], $question->id);
                $this->assertCount(count($answered), $expected[$question->id]['answer_has'] ?? [], $question->id);
            } else {
                $this->assertSame($answered, $expected[$question->id]['source_parts'] ?? null, $question->id);
            }
        }

        $this->assertCount(count($questions), $cases);
    }

    #[Test]
    public function the_dataset_has_each_kind_of_case(): void
    {
        $cases = (new AnswersEval)->dataset()->cases->all();

        $this->assertContains(false, array_map(fn ($case): bool => $case->expected['names_source'], $cases), 'No case expects an answer with no source.');
        $this->assertContains(Channel::DriverApp->value, array_map(fn ($case): string => $case->input['channel'], $cases), 'No case is from the driver app.');
        $this->assertNotEmpty(array_filter($cases, fn ($case): bool => preg_match('/\p{Arabic}/u', $case->input['question']) === 1), 'No case is in Arabic.');
        $this->assertNotEmpty(array_filter($cases, fn ($case): bool => isset($case->input['trip_requested_at'])), 'No case attaches a trip: no answer needs a tool and an article.');

        // A case of this eval is a first message, so it has no case of the group follow_up. The group exact measures the search only.
        foreach (array_diff(RetrievalEval::Groups, ['follow_up', 'exact']) as $group) {
            $this->assertNotEmpty(array_filter($cases, fn ($case): bool => $case->group === $group), "No case is in the group {$group} of the question set.");
        }
    }
}
