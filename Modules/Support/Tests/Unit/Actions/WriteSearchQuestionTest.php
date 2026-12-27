<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\WriteSearchQuestion;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Enums\SearchQuestionOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * The search question of a message in each mode (ADR 0045). The small model is a fake: these tests hold the decisions
 * of the code, and the eval `retrieval` with the group `follow_up` measures the questions that the model writes.
 */
class WriteSearchQuestionTest extends TestCase
{
    private const string FollowUp = 'And if I do it?';

    private const string Written = 'What happens if the rider cancels the trip?';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.context.limit' => 8, 'support.conversations.search_question.mode' => 'written']);
    }

    #[Test]
    public function by_default_the_search_question_is_the_words_of_the_user_and_no_request_is_made(): void
    {
        $this->assertSame('own', (require module_path('Support', 'config/config.php'))['conversations']['search_question']['mode']);
        config(['support.conversations.search_question.mode' => 'own']);
        SearchQuestionAgent::fake()->preventStrayPrompts();

        $search = WriteSearchQuestion::make()->handle(self::FollowUp, self::history());

        $this->assertSame([self::FollowUp, SearchQuestionOrigin::Own, true], [$search->text, $search->origin, $search->needs_help_articles]);
        SearchQuestionAgent::assertNeverPrompted();
    }

    #[Test]
    public function the_mode_joined_puts_the_question_of_the_last_turn_before_the_message_with_no_request(): void
    {
        config(['support.conversations.search_question.mode' => 'joined']);
        SearchQuestionAgent::fake()->preventStrayPrompts();

        $search = WriteSearchQuestion::make()->handle(self::FollowUp, self::history(2));
        $first = WriteSearchQuestion::make()->handle(self::FollowUp);

        $this->assertSame(["Question 2?\n".self::FollowUp, SearchQuestionOrigin::Joined], [$search->text, $search->origin]);
        $this->assertSame([self::FollowUp, SearchQuestionOrigin::Own], [$first->text, $first->origin]);
        SearchQuestionAgent::assertNeverPrompted();
    }

    #[Test]
    public function the_mode_written_gives_the_question_of_the_small_model_and_its_decision(): void
    {
        SearchQuestionAgent::fake([['question' => ' '.self::Written.' ', 'needs_help_articles' => false]])->preventStrayPrompts();

        $search = WriteSearchQuestion::make()->handle(self::FollowUp, self::history());

        $this->assertSame([self::Written, SearchQuestionOrigin::Written, false], [$search->text, $search->origin, $search->needs_help_articles]);
        SearchQuestionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === config('support.conversations.search_question.model')
            && str_contains($prompt->prompt, 'User: Question 1?')
            && str_contains($prompt->prompt, self::FollowUp));
    }

    #[Test]
    public function the_small_model_reads_the_last_turns_only(): void
    {
        config(['support.conversations.search_question.earlier_turns' => 2]);
        SearchQuestionAgent::fake([['question' => self::Written, 'needs_help_articles' => true]])->preventStrayPrompts();

        WriteSearchQuestion::make()->handle(self::FollowUp, self::history(3));

        SearchQuestionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'Question 1?')
            && str_contains($prompt->prompt, 'Question 2?')
            && str_contains($prompt->prompt, 'Question 3?'));
    }

    #[Test]
    public function a_first_message_makes_a_request_only_when_its_letters_are_mostly_not_latin(): void
    {
        SearchQuestionAgent::fake([['question' => 'How do I cancel a trip?', 'needs_help_articles' => true]])->preventStrayPrompts();

        $english = WriteSearchQuestion::make()->handle('How do I cancel a trip in Zürich?');
        $arabic = WriteSearchQuestion::make()->handle('كيف ألغي رحلتي؟');

        $this->assertSame(SearchQuestionOrigin::Own, $english->origin);
        $this->assertSame(['How do I cancel a trip?', SearchQuestionOrigin::Written], [$arabic->text, $arabic->origin]);
        $this->assertSame([null, 'كيف ألغي رحلتي؟'], [$english->user_text, $arabic->user_text]);
        SearchQuestionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, '<conversation>'));
    }

    #[Test]
    #[DataProvider('messagesWithNoRequest')]
    public function a_message_that_needs_no_search_or_may_cause_no_request_keeps_its_words(string $question, int $limit, bool $canAsk): void
    {
        config(['support.articles.context.limit' => $limit]);
        SearchQuestionAgent::fake()->preventStrayPrompts();

        $search = WriteSearchQuestion::make()->handle($question, self::history(), $canAsk);

        $this->assertSame([$question, SearchQuestionOrigin::Own, true], [$search->text, $search->origin, $search->needs_help_articles]);
        SearchQuestionAgent::assertNeverPrompted();
    }

    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function messagesWithNoRequest(): array
    {
        return [
            'the retrieval is off' => [self::FollowUp, 0, true],
            'the message is too short for a search' => ['?', 8, true],
            'the user is at the daily token budget' => [self::FollowUp, 8, false],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function an_error_of_the_ai_provider_gives_the_words_of_the_user_and_a_warning_with_no_text(Throwable $failure): void
    {
        SearchQuestionAgent::fake(fn () => throw $failure);
        $log = Log::spy();

        $search = WriteSearchQuestion::make()->handle(self::FollowUp, self::history());

        $this->assertSame([self::FollowUp, SearchQuestionOrigin::Failed, true], [$search->text, $search->origin, $search->needs_help_articles]);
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
     * A result that is not valid can also have `needs_help_articles` false. Code must not obey it: the search runs.
     *
     * @param  array<string, mixed>  $result
     */
    #[Test]
    #[DataProvider('resultsThatAreNotValid')]
    public function a_result_that_is_not_valid_gives_the_words_of_the_user_and_never_stops_the_search(array $result, string $field): void
    {
        SearchQuestionAgent::fake([$result]);
        $log = Log::spy();

        $search = WriteSearchQuestion::make()->handle(self::FollowUp, self::history());

        $this->assertSame([self::FollowUp, SearchQuestionOrigin::Failed, true], [$search->text, $search->origin, $search->needs_help_articles]);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['fields' => [$field]]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function resultsThatAreNotValid(): array
    {
        return [
            'an empty question' => [['question' => '', 'needs_help_articles' => false], 'question'],
            'a question above the limit' => [['question' => str_repeat('a', SearchQuestionAgent::MaxQuestionLength + 1), 'needs_help_articles' => false], 'question'],
            'a result that the output limit cut' => [['needs_help_articles' => false], 'question'],
        ];
    }

    /**
     * @return list<Message>
     */
    private static function history(int $turns = 1): array
    {
        $messages = [];

        for ($turn = 1; $turn <= $turns; $turn++) {
            array_push($messages, new UserMessage("Question {$turn}?"), new AssistantMessage("Answer {$turn}."));
        }

        return $messages;
    }
}
