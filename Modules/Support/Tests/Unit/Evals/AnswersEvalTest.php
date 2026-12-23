<?php

namespace Modules\Support\Tests\Unit\Evals;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Modules\Ai\Evals\EvalCase;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Evals\AnswersEval;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswersEvalTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    private const string QUESTION = 'How do I pay it?';

    private const string ANSWER = "Your trip 260 is not paid. Open the trip in the app, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]";

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create(['email' => 'sara@oktopus.test', 'timezone' => 'Asia/Dubai']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'unpaid-trip-policy']);
    }

    #[Test]
    public function an_answer_that_names_the_expected_source_passes_each_field(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180)]);

        $result = (new AnswersEval)->run($this->case(), null);

        $this->assertTrue($result->passed());
        $this->assertSame(['names_source', 'source_exists', 'source', 'answer_has', 'plain_text', 'max_words', 'steps'], array_map(fn ($check): string => $check->field, $result->checks));
        $this->assertSame(5400, $result->inputTokens);
    }

    #[Test]
    public function the_result_keeps_the_text_without_the_source_line_the_sources_and_the_articles_of_the_block(): void
    {
        HelpArticle::query()->where('slug', 'pay-an-unpaid-trip')->delete();
        $this->withRetrievalFor(self::QUESTION, audience: HelpArticleAudience::Rider);
        SupportAgent::fake([$this->textResponse(self::ANSWER."\n[SOURCE: pay-with-cash]", 5400, 180)]);

        $result = (new AnswersEval)->run($this->case(), null);

        $this->assertSame([
            'text' => 'Your trip 260 is not paid. Open the trip in the app, and tap Pay.',
            'sources' => ['pay-an-unpaid-trip'],
            'unknown_sources' => ['pay-with-cash'],
            'help_articles' => ['pay-an-unpaid-trip'],
            'tool_calls' => [],
            'steps' => 1,
        ], $result->answer);
    }

    #[Test]
    public function an_answer_with_no_source_line_fails_names_source_and_source(): void
    {
        SupportAgent::fake([$this->textResponse('Open the trip in the app, and tap Pay.', 5400, 180)]);

        $result = (new AnswersEval)->run($this->case(), null);

        $this->assertFalse($result->passed());
        $this->assertSame([true, false], [$result->check('names_source')?->expected, $result->check('names_source')?->actual]);
        $this->assertFalse($result->check('source')?->passed);
        $this->assertTrue($result->check('source_exists')?->passed);
    }

    #[Test]
    public function a_slug_that_the_reader_cannot_open_fails_source_exists_and_still_names_a_source(): void
    {
        SupportAgent::fake([$this->textResponse("An admin decides.\n[SOURCE: unpaid-trip-policy]", 5400, 180)]);

        $result = (new AnswersEval)->run($this->case(['answer_has' => null]), null);

        $this->assertTrue($result->check('names_source')?->passed);
        $this->assertSame(['unpaid-trip-policy'], $result->check('source_exists')?->actual);
        $this->assertFalse($result->check('source_exists')->passed);
        $this->assertFalse($result->check('source')?->passed);
    }

    #[Test]
    public function a_case_that_expects_no_source_fails_when_the_answer_names_one(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180), $this->textResponse('You had 2 trips in November.', 5400, 180)]);

        $named = (new AnswersEval)->run($this->case(['names_source' => false, 'source' => null, 'answer_has' => null]), null);
        $none = (new AnswersEval)->run($this->case(['names_source' => false, 'source' => null, 'answer_has' => null]), null);

        $this->assertFalse($named->check('names_source')?->passed);
        $this->assertTrue($none->check('names_source')?->passed);
    }

    #[Test]
    public function a_source_line_does_not_count_in_max_words(): void
    {
        SupportAgent::fake([$this->textResponse(self::ANSWER, 5400, 180)]);

        $result = (new AnswersEval)->run($this->case(['max_words' => 15]), null);

        $this->assertSame(15, $result->check('max_words')?->actual);
        $this->assertTrue($result->check('max_words')->passed);
    }

    #[Test]
    public function an_error_of_the_ai_provider_is_an_error_result(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        $result = (new AnswersEval)->run($this->case(), null);

        $this->assertSame('The assistant did not answer in time. Try again.', $result->error);
        $this->assertFalse($result->passed());
    }

    /**
     * @param  array<string, mixed>  $expected  a null value removes the field
     */
    private function case(array $expected = []): EvalCase
    {
        return new EvalCase(
            'sara-how-to-pay',
            'edge',
            ['user' => 'sara@oktopus.test', 'channel' => 'user-app', 'asked_at' => '2026-12-01T10:00:00+04:00', 'question' => self::QUESTION],
            array_filter([
                'names_source' => true,
                'source_exists' => true,
                'source' => ['pay-an-unpaid-trip'],
                'answer_has' => ['260'],
                'plain_text' => true,
                'max_words' => 120,
                'steps' => 2,
                ...$expected,
            ], fn (mixed $value): bool => $value !== null),
        );
    }
}
