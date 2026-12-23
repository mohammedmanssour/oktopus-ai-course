<?php

namespace Modules\Support\Tests\Unit\Evals;

use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\File;
use Modules\Ai\Evals\Scorer;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\AnswersEval;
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

    #[Test]
    public function the_dataset_has_each_kind_of_case(): void
    {
        $cases = (new AnswersEval)->dataset()->cases->all();

        $this->assertContains(false, array_map(fn ($case): bool => $case->expected['names_source'], $cases), 'No case expects an answer with no source.');
        $this->assertContains(Channel::DriverApp->value, array_map(fn ($case): string => $case->input['channel'], $cases), 'No case is from the driver app.');
        $this->assertNotEmpty(array_filter($cases, fn ($case): bool => preg_match('/\p{Arabic}/u', $case->input['question']) === 1), 'No case is in Arabic.');
        $this->assertNotEmpty(array_filter($cases, fn ($case): bool => isset($case->input['trip_requested_at'])), 'No case attaches a trip: no answer needs a tool and an article.');
    }
}
