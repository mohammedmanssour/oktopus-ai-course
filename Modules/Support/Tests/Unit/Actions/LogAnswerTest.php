<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Modules\Support\Actions\LogAnswer;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Data\SourceData;
use Modules\Support\Data\ToolCallData;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Enums\SearchQuestionOrigin;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LogAnswerTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    #[Test]
    public function it_logs_the_usage_the_steps_and_the_id_of_the_run_and_not_the_text(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(65, 596);
        $answer->meta->invocation_id = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';
        Log::shouldReceive('info')->once()->with('The model answered a question.', [
            'user_id' => $user->id,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 65,
            'output_tokens' => 596,
            'cache_read_tokens' => null,
            'cache_write_tokens' => null,
            'is_complete' => true,
            'steps' => 1,
            'tool_calls' => 0,
            'reached_step_limit' => false,
            'reached_context_limit' => false,
            'invocation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10',
            'sources' => [],
            'no_answer' => false,
        ]);
        Log::shouldReceive('warning')->never();

        LogAnswer::make()->handle($user, $answer);
    }

    #[Test]
    public function with_the_help_articles_of_the_question_the_line_names_the_slugs_the_first_similarity_and_the_state_of_the_retrieval(): void
    {
        $user = User::factory()->create();
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(function (array $context): bool {
            $this->assertSame(['pay-an-unpaid-trip', 'payment-methods'], $context['help_articles']);
            $this->assertSame(0.396, $context['help_articles_first_similarity']);
            $this->assertNull($context['help_articles_first_score']);
            $this->assertSame(1, $context['help_articles_not_fit']);
            $this->assertSame(0, $context['help_articles_parent_chunks']);
            $this->assertSame('completed', $context['help_articles_retrieval']);
            $this->assertStringNotContainsString('tap Pay', (string) json_encode($context));

            return true;
        }));

        LogAnswer::make()->handle($user, $this->answer(65, 596), $this->retrieved(['pay-an-unpaid-trip' => 'Open the trip, and tap Pay.', 'payment-methods' => 'Oktopus accepts cards.'], notFit: 1));
    }

    /**
     * A search is one more step of the run. The line has the count and the articles, and never the text of a query:
     * the model writes a query from a tool result, so it can hold words of a trip.
     */
    #[Test]
    public function with_the_chunks_of_the_turn_the_line_has_the_count_of_the_searches_and_the_articles_that_they_found(): void
    {
        $user = User::factory()->create();
        $turn = TurnChunks::ofRetrieved($this->retrieved());
        $turn->addSearch([$this->foundChunk('when-the-driver-cancels', 'The cancellation costs you nothing.')]);
        $turn->addSearch();
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(function (array $context): bool {
            $this->assertSame(['pay-an-unpaid-trip'], $context['help_articles']);
            $this->assertSame(2, $context['help_article_searches']);
            $this->assertSame(['when-the-driver-cancels'], $context['help_articles_found']);
            $this->assertGreaterThan(0, $context['help_article_tokens']);
            $this->assertSame([0, 0], [$context['help_article_chunks_repeated'], $context['help_article_chunks_left_out']]);
            $this->assertStringNotContainsString('costs you nothing', (string) json_encode($context));

            return true;
        }));

        LogAnswer::make()->handle($user, $this->answer(65, 596), $this->retrieved(), $turn);
    }

    /**
     * The count of the chunks above the budget is the sign of a budget that is too small (ADR 0043).
     */
    #[Test]
    public function the_line_counts_the_repeated_chunks_and_the_chunks_above_the_budget_of_the_turn(): void
    {
        config(['support.articles.turn.max_chunks' => 2]);
        $turn = TurnChunks::ofRetrieved($this->retrieved(['cancel-a-trip' => 'You can cancel.']));
        $turn->addSearch([
            $this->foundChunk('cancel-a-trip', 'You can cancel.'),
            $this->foundChunk('when-the-driver-cancels', 'The cancellation costs you nothing.'),
            $this->foundChunk('request-a-trip', 'Select a pickup point.'),
        ]);
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(
            fn (array $context): bool => [$context['help_article_chunks_repeated'], $context['help_article_chunks_left_out']] === [1, 1],
        ));

        LogAnswer::make()->handle(User::factory()->create(), $this->answer(65, 596), turn: $turn);
    }

    #[Test]
    public function without_the_chunks_of_the_turn_the_line_has_no_count_of_searches(): void
    {
        $user = User::factory()->create();
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(fn (array $context): bool => ! array_key_exists('help_article_searches', $context)));

        LogAnswer::make()->handle($user, $this->answer(65, 596), $this->retrieved());
    }

    #[Test]
    public function the_line_names_the_sources_and_a_slug_that_the_reader_cannot_open_is_a_warning(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(65, 596);
        $answer->meta->invocation_id = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';
        $answer->sources = [SourceData::fromArray(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip'])];
        $answer->unknown_sources = ['unpaid-trip-policy'];
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(fn (array $context): bool => $context['sources'] === ['pay-an-unpaid-trip']));
        Log::shouldReceive('warning')->once()->with('An answer named a help article that its reader cannot open.', [
            'user_id' => $user->id,
            'invocation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10',
            'unknown_sources' => ['unpaid-trip-policy'],
        ]);

        LogAnswer::make()->handle($user, $answer);
    }

    /**
     * The line of a refusal has the flag, no source, and the near articles of the block. A count of these lines is
     * the count of the questions that the help articles do not answer.
     */
    #[Test]
    public function the_line_of_a_refusal_has_the_flag_and_the_articles_of_its_block(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(65, 596);
        $answer->no_answer = true;
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(
            fn (array $context): bool => $context['no_answer'] === true && $context['sources'] === [] && $context['help_articles'] === ['payment-methods'] && $context['help_articles_first_similarity'] === 0.396,
        ));
        Log::shouldReceive('warning')->never();

        LogAnswer::make()->handle($user, $answer, $this->retrieved(['payment-methods' => 'Oktopus accepts cards.']));
    }

    #[Test]
    public function an_answer_that_is_not_a_refusal_has_the_flag_false(): void
    {
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(fn (array $context): bool => $context['no_answer'] === false));

        LogAnswer::make()->handle(User::factory()->create(), $this->answer(65, 596));
    }

    #[Test]
    public function a_slug_that_the_turn_did_not_retrieve_is_a_warning(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(65, 596);
        $answer->meta->invocation_id = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';
        $answer->unretrieved_sources = ['payment-methods'];
        Log::shouldReceive('info')->once();
        Log::shouldReceive('warning')->once()->with('An answer named a help article that its turn did not retrieve.', [
            'user_id' => $user->id,
            'invocation_id' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10',
            'unretrieved_sources' => ['payment-methods'],
        ]);

        LogAnswer::make()->handle($user, $answer);
    }

    #[Test]
    public function a_failed_search_and_a_retrieval_that_is_off_are_in_the_line(): void
    {
        $user = User::factory()->create();
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(
            fn (array $context): bool => $context['help_articles'] === [] && $context['help_articles_first_similarity'] === null && $context['help_articles_retrieval'] === 'unavailable',
        ));
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(
            fn (array $context): bool => $context['help_articles'] === [] && $context['help_articles_retrieval'] === 'off',
        ));

        LogAnswer::make()->handle($user, $this->answer(65, 596), RetrievedHelpArticlesData::without(RetrievalStatus::Unavailable));
        LogAnswer::make()->handle($user, $this->answer(65, 596), RetrievedHelpArticlesData::without(RetrievalStatus::Off));
    }

    #[Test]
    public function an_answer_at_the_step_limit_is_a_warning(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(77527, 1001, isComplete: false, reachedStepLimit: true);
        $answer->meta->steps = 5;
        $answer->meta->tool_calls = 6;
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::type('array'));
        Log::shouldReceive('warning')->once()->with('An answer reached the step limit of the agent.', [
            'user_id' => $user->id,
            'steps' => 5,
            'tool_calls' => 6,
            'input_tokens' => 77527,
        ]);

        LogAnswer::make()->handle($user, $answer);
    }

    #[Test]
    public function it_logs_each_tool_call_with_its_arguments(): void
    {
        $user = User::factory()->create();
        $answer = $this->answer(9100, 420);
        $answer->meta->steps = 3;
        $answer->meta->tool_calls = 2;
        $answer->tool_calls = [
            ToolCallData::fromArray(['name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 50]]),
            ToolCallData::fromArray(['name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 20]]),
        ];
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::type('array'));
        Log::shouldReceive('info')->once()->with('The model called a tool.', ['user_id' => $user->id, 'name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 50]]);
        Log::shouldReceive('info')->once()->with('The model called a tool.', ['user_id' => $user->id, 'name' => 'ListTrips', 'arguments' => ['status' => 'cancelled', 'limit' => 20]]);

        LogAnswer::make()->handle($user, $answer);
    }

    #[Test]
    public function with_the_search_question_the_line_has_its_origin_and_not_its_text(): void
    {
        $user = User::factory()->create();
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(function (array $context): bool {
            $this->assertSame('failed', $context['help_articles_search_question']);
            $this->assertStringNotContainsString('And if I do it?', (string) json_encode($context));

            return true;
        }));

        LogAnswer::make()->handle($user, $this->answer(65, 596), $this->retrieved(), search: SearchQuestionData::own('And if I do it?', SearchQuestionOrigin::Failed));
    }

    /**
     * The hypothetical answer is an invented rule, so the line has only the sign that the search used one.
     */
    #[Test]
    public function with_a_hypothetical_answer_the_line_says_so_and_does_not_have_its_text(): void
    {
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(function (array $context): bool {
            $this->assertSame([true, false], [$context['help_articles_hyde'], $context['help_articles_hyde_failed']]);
            $this->assertStringNotContainsString('select cash', (string) json_encode($context));

            return true;
        }));

        LogAnswer::make()->handle(User::factory()->create(), $this->answer(65, 596), $this->retrieved(), search: SearchQuestionData::fromArray(['text' => 'cash?', 'hypothetical_answer' => 'You can select cash in the app.']));
    }

    #[Test]
    public function the_line_has_the_time_of_the_block_and_the_time_and_the_tokens_of_each_step_before_it(): void
    {
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(function (array $context): bool {
            $this->assertSame(1210, $context['help_articles_ms']);
            $this->assertSame(['division' => 823], $context['help_articles_step_ms']);
            $this->assertSame([610, 35], [$context['help_articles_step_input_tokens'], $context['help_articles_step_output_tokens']]);

            return true;
        }));
        $articles = $this->retrieved();
        $articles->duration_ms = 1210;

        LogAnswer::make()->handle(User::factory()->create(), $this->answer(65, 596), $articles, search: SearchQuestionData::fromArray(['text' => 'Cash, and a tip?', 'step_ms' => ['division' => 823], 'input_tokens' => 610, 'output_tokens' => 35]));
    }

    #[Test]
    public function with_a_divided_message_the_line_has_the_count_of_its_parts_and_not_their_text(): void
    {
        Log::shouldReceive('info')->once()->with('The model answered a question.', Mockery::on(function (array $context): bool {
            $this->assertSame([2, false], [$context['help_articles_parts'], $context['help_articles_division_failed']]);
            $this->assertStringNotContainsString('cash', (string) json_encode($context));

            return true;
        }));

        LogAnswer::make()->handle(User::factory()->create(), $this->answer(65, 596), $this->retrieved(), search: SearchQuestionData::fromArray(['text' => 'Cash, and a tip?', 'parts' => ['Can I pay in cash?', 'How do I tip?']]));
    }
}
