<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\DivideQuestion;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\SearchQuestionOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * The sub-questions of a message (ADR 0053). The small model is a fake: these tests hold the decisions of the code, and the
 * eval `retrieval` with the group `two_part` measures how the model divides.
 */
class DivideQuestionTest extends TestCase
{
    private const string Message = 'Can I pay in cash, and how do I change my email address?';

    private const array Parts = ['Can I pay for my trip in cash?', 'How do I change my email address?'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.context.limit' => 4, 'support.articles.sub_questions.enabled' => true]);
    }

    #[Test]
    public function by_default_the_step_is_off_and_no_request_is_made(): void
    {
        $this->assertFalse((require module_path('Support', 'config/config.php'))['articles']['sub_questions']['enabled']);
        config(['support.articles.sub_questions.enabled' => false]);
        SubQuestionAgent::fake()->preventStrayPrompts();
        $search = SearchQuestionData::own(self::Message);

        $this->assertSame($search, DivideQuestion::make()->handle($search));
        SubQuestionAgent::assertNeverPrompted();
    }

    #[Test]
    public function a_message_with_two_parts_gets_its_questions_and_keeps_its_text(): void
    {
        SubQuestionAgent::fake([['questions' => [' '.self::Parts[0].' ', self::Parts[1]]]])->preventStrayPrompts();

        $divided = DivideQuestion::make()->handle(SearchQuestionData::own(self::Message));

        $this->assertSame([self::Message, self::Parts, false], [$divided->text, $divided->parts, $divided->division_failed]);
        SubQuestionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === config('support.articles.sub_questions.model')
            && str_contains($prompt->prompt, self::Message));
    }

    /**
     * The small model can change a word of a message with one subject. So the search uses the text that it had.
     */
    #[Test]
    public function a_message_with_one_part_is_searched_with_its_own_text(): void
    {
        config(['support.articles.sub_questions.only_with_signs' => false]);
        SubQuestionAgent::fake([['questions' => ['Can I use cash for a trip?']]]);

        $divided = DivideQuestion::make()->handle(SearchQuestionData::own('Can I pay in cash?'));

        $this->assertSame(['Can I pay in cash?', [], false], [$divided->text, $divided->parts, $divided->division_failed]);
    }

    #[Test]
    public function only_a_message_with_a_sign_of_two_parts_makes_a_request(): void
    {
        $this->assertTrue((require module_path('Support', 'config/config.php'))['articles']['sub_questions']['only_with_signs']);
        SubQuestionAgent::fake()->preventStrayPrompts();
        $search = SearchQuestionData::own('How do I pay it?');

        $this->assertSame($search, DivideQuestion::make()->handle($search));
        SubQuestionAgent::assertNeverPrompted();

        config(['support.articles.sub_questions.only_with_signs' => false]);
        SubQuestionAgent::fake([['questions' => ['How do I pay it?']]]);
        DivideQuestion::make()->handle($search);
        SubQuestionAgent::assertPrompted(fn (): bool => true);
    }

    #[Test]
    public function the_time_of_the_step_is_in_the_result_also_when_it_failed(): void
    {
        SubQuestionAgent::fake([['questions' => self::Parts], ['questions' => []]]);

        $divided = DivideQuestion::make()->handle(SearchQuestionData::own(self::Message));
        $failed = DivideQuestion::make()->handle(SearchQuestionData::own(self::Message));

        $this->assertSame([['division'], false], [array_keys($divided->step_ms), $divided->division_failed]);
        $this->assertSame([['division'], true], [array_keys($failed->step_ms), $failed->division_failed]);
    }

    #[Test]
    public function a_written_search_question_is_divided_and_keeps_its_origin_and_the_words_of_the_user(): void
    {
        SubQuestionAgent::fake([['questions' => self::Parts]]);

        $divided = DivideQuestion::make()->handle(SearchQuestionData::fromArray(['text' => self::Message, 'user_text' => 'And for that one?', 'origin' => SearchQuestionOrigin::Written]));

        $this->assertSame([self::Message, 'And for that one?', SearchQuestionOrigin::Written, self::Parts], [$divided->text, $divided->user_text, $divided->origin, $divided->parts]);
        SubQuestionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'And for that one?'));
    }

    /**
     * @param  array<string, mixed>  $search
     */
    #[Test]
    #[DataProvider('messagesWithNoRequest')]
    public function a_message_that_needs_no_search_or_may_cause_no_request_is_not_divided(array $search, int $limit, bool $canAsk): void
    {
        config(['support.articles.context.limit' => $limit]);
        SubQuestionAgent::fake()->preventStrayPrompts();

        $divided = DivideQuestion::make()->handle(SearchQuestionData::fromArray($search), $canAsk);

        $this->assertSame([[], false], [$divided->parts, $divided->division_failed]);
        SubQuestionAgent::assertNeverPrompted();
    }

    /**
     * @return array<string, array{array<string, mixed>, int, bool}>
     */
    public static function messagesWithNoRequest(): array
    {
        return [
            'the retrieval is off' => [['text' => self::Message], 0, true],
            'the message is too short for a search' => [['text' => '?'], 4, true],
            'the message needs no help article' => [['text' => self::Message, 'needs_help_articles' => false], 4, true],
            'the user is at the daily token budget' => [['text' => self::Message], 4, false],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function an_error_of_the_ai_provider_gives_the_complete_message_and_a_warning_with_no_text(Throwable $failure): void
    {
        SubQuestionAgent::fake(fn () => throw $failure);
        $log = Log::spy();

        $divided = DivideQuestion::make()->handle(SearchQuestionData::own(self::Message));

        $this->assertSame([self::Message, [], true], [$divided->text, $divided->parts, $divided->division_failed]);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['exception' => $failure::class]);
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function failures(): array
    {
        return [
            'no connection, or a timeout' => [ProviderConnectionException::forProvider('anthropic')],
            'overloaded' => [ProviderOverloadedException::forProvider('anthropic')],
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $reason
     */
    #[Test]
    #[DataProvider('resultsThatAreNotValid')]
    public function a_result_that_is_not_valid_gives_the_complete_message(array $result, array $reason): void
    {
        SubQuestionAgent::fake([$result]);
        $log = Log::spy();

        $divided = DivideQuestion::make()->handle(SearchQuestionData::own(self::Message));

        $this->assertSame([[], true], [$divided->parts, $divided->division_failed]);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === $reason);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function resultsThatAreNotValid(): array
    {
        return [
            'no question' => [['questions' => []], ['fields' => ['questions']]],
            'four questions' => [['questions' => ['a?', 'b?', 'c?', 'd?']], ['fields' => ['questions']]],
            'an empty question' => [['questions' => ['Can I pay in cash?', '']], ['fields' => ['questions.1']]],
            'a result that the output limit cut' => [[], ['fields' => ['questions']]],
            'two equal questions' => [['questions' => ['Can I pay in cash?', ' can I  pay in cash? ']], ['reason' => 'two equal parts']],
        ];
    }
}
