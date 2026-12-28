<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\WriteHypotheticalAnswer;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Data\SearchQuestionData;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;
use ValueError;

/**
 * The hypothetical answer of a message (HyDE, ADR 0054). The small model is a fake: these tests hold the decisions of the
 * code, and the eval `retrieval` measures the search.
 */
class WriteHypotheticalAnswerTest extends TestCase
{
    private const string Answer = 'You can pay for a trip in cash. Select cash in the app.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.articles.context.limit' => 4, 'support.articles.hyde.mode' => 'replace']);
    }

    #[Test]
    public function by_default_the_mode_is_off_and_no_request_is_made(): void
    {
        $this->assertSame('off', (require module_path('Support', 'config/config.php'))['articles']['hyde']['mode']);
        config(['support.articles.hyde.mode' => 'off']);
        HypotheticalAnswerAgent::fake()->preventStrayPrompts();
        $search = SearchQuestionData::own('cash?');

        $this->assertSame($search, WriteHypotheticalAnswer::make()->handle($search, Channel::UserApp));
        HypotheticalAnswerAgent::assertNeverPrompted();
    }

    #[Test]
    public function a_mode_that_does_not_exist_is_an_error(): void
    {
        config(['support.articles.hyde.mode' => 'on']);

        $this->expectException(ValueError::class);

        WriteHypotheticalAnswer::make()->handle(SearchQuestionData::own('cash?'), Channel::UserApp);
    }

    #[Test]
    public function the_search_gets_the_text_and_keeps_the_question_and_the_model_gets_the_app(): void
    {
        HypotheticalAnswerAgent::fake(["  You can pay for a trip in cash.\nSelect cash in the app. "])->preventStrayPrompts();

        $written = WriteHypotheticalAnswer::make()->handle(SearchQuestionData::own('cash?'), Channel::DriverApp);

        $this->assertSame(['cash?', self::Answer, false], [$written->text, $written->hypothetical_answer, $written->hypothetical_answer_failed]);
        HypotheticalAnswerAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === config('support.articles.hyde.model')
            && str_contains($prompt->prompt, 'cash?')
            && str_contains($prompt->prompt, 'App: driver-app'));
    }

    /**
     * @param  array<string, mixed>  $search
     */
    #[Test]
    #[DataProvider('messagesWithNoRequest')]
    public function a_message_that_needs_no_search_or_may_cause_no_request_gets_no_text(array $search, int $limit, bool $canAsk): void
    {
        config(['support.articles.context.limit' => $limit]);
        HypotheticalAnswerAgent::fake()->preventStrayPrompts();

        $written = WriteHypotheticalAnswer::make()->handle(SearchQuestionData::fromArray($search), Channel::UserApp, $canAsk);

        $this->assertSame([null, false], [$written->hypothetical_answer, $written->hypothetical_answer_failed]);
        HypotheticalAnswerAgent::assertNeverPrompted();
    }

    /**
     * @return array<string, array{array<string, mixed>, int, bool}>
     */
    public static function messagesWithNoRequest(): array
    {
        return [
            'the retrieval is off' => [['text' => 'cash?'], 0, true],
            'the message is too short for a search' => [['text' => '?'], 4, true],
            'the message needs no help article' => [['text' => 'Thank you.', 'needs_help_articles' => false], 4, true],
            'the message is divided' => [['text' => 'Cash, and a tip?', 'parts' => ['Can I pay in cash?', 'How do I tip?']], 4, true],
            'the user is at the daily token budget' => [['text' => 'cash?'], 4, false],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function an_error_of_the_ai_provider_gives_the_question_and_a_warning_with_no_text(Throwable $failure): void
    {
        HypotheticalAnswerAgent::fake(fn () => throw $failure);
        $log = Log::spy();

        $written = WriteHypotheticalAnswer::make()->handle(SearchQuestionData::own('cash?'), Channel::UserApp);

        $this->assertSame(['cash?', null, true], [$written->text, $written->hypothetical_answer, $written->hypothetical_answer_failed]);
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

    #[Test]
    public function an_empty_text_is_a_failure(): void
    {
        HypotheticalAnswerAgent::fake([" \n "]);
        $log = Log::spy();

        $written = WriteHypotheticalAnswer::make()->handle(SearchQuestionData::own('cash?'), Channel::UserApp);

        $this->assertSame([null, true], [$written->hypothetical_answer, $written->hypothetical_answer_failed]);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['reason' => 'empty text']);
    }
}
