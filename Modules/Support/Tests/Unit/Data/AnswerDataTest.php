<?php

namespace Modules\Support\Tests\Unit\Data;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Responses\Data\FinishReason;
use Modules\Ai\Context\LimitedRuns;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\TurnArticles;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerDataTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    #[Test]
    public function a_complete_answer_keeps_its_text_its_model_and_its_usage(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse(inputTokens: 2664, outputTokens: 590));

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertSame('claude-sonnet-5-5', $answer->meta->model);
        $this->assertSame(2664, $answer->meta->input_tokens);
        $this->assertSame(590, $answer->meta->output_tokens);
        $this->assertTrue($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_of_a_run_that_the_context_limit_ended_is_not_complete(): void
    {
        $response = $this->agentResponse();
        app(LimitedRuns::class)->mark($response->invocationId, 0);

        $answer = AnswerData::fromAgentResponse($response, 5);

        $this->assertTrue($answer->meta->reached_context_limit);
        $this->assertFalse($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_of_a_run_below_the_context_limit_did_not_reach_it(): void
    {
        $this->assertFalse(AnswerData::fromAgentResponse($this->agentResponse(), 5)->meta->reached_context_limit);
    }

    #[Test]
    public function an_answer_that_reached_the_output_limit_is_not_complete_and_keeps_its_usage(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse('The final fare uses the', FinishReason::Length, 2664, 2000));

        $this->assertSame('The final fare uses the', $answer->text);
        $this->assertFalse($answer->meta->is_complete);
        $this->assertSame(2000, $answer->meta->output_tokens);
    }

    #[Test]
    public function an_answer_whose_last_step_ended_with_tool_calls_reached_the_step_limit_and_is_not_complete(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse('', FinishReason::ToolCalls, 14601, 120));

        $this->assertSame('', $answer->text);
        $this->assertTrue($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_that_used_each_step_of_the_limit_reached_it_and_is_not_complete(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponseWithToolCall('ListTrips', ['limit' => 20], '{"data":[]}'), maxSteps: 2);

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertTrue($answer->meta->reached_step_limit);
        $this->assertFalse($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_below_the_step_limit_is_complete(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponseWithToolCall('ListTrips', ['limit' => 20], '{"data":[]}'), maxSteps: 3);

        $this->assertFalse($answer->meta->reached_step_limit);
        $this->assertTrue($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_with_a_tool_call_keeps_the_call_and_counts_the_steps_and_the_tokens_of_each_step(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponseWithToolCall('LookupTrip', ['trip_id' => 236], '{"data":{"id":236}}'));

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertCount(1, $answer->tool_calls);
        $this->assertSame('LookupTrip', $answer->tool_calls[0]->name);
        $this->assertSame(['trip_id' => 236], $answer->tool_calls[0]->arguments);
        $this->assertSame(2, $answer->meta->steps);
        $this->assertSame(1, $answer->meta->tool_calls);
        $this->assertSame(5700, $answer->meta->input_tokens);
        $this->assertSame(210, $answer->meta->output_tokens);
        $this->assertTrue($answer->meta->is_complete);
    }

    /**
     * A direct answer goes to a rider or a driver, who never reads a marker (ADR 0035).
     */
    #[Test]
    public function with_the_channel_of_the_reader_the_source_lines_become_sources_and_an_unknown_slug_is_kept_apart(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods']);
        $turn = TurnArticles::ofRetrieved($this->retrieved());

        $answer = AnswerData::fromAgentResponse($this->agentResponse("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: pay-with-cash]\n[SOURCE: payment-methods]"), 5, Channel::UserApp, $turn);

        $this->assertSame('Open the trip, and tap Pay.', $answer->text);
        $this->assertSame(['pay-an-unpaid-trip'], $answer->sourceSlugs());
        $this->assertSame('Settle an unpaid trip', $answer->sources[0]->title);
        $this->assertSame(['pay-with-cash'], $answer->unknown_sources);
        $this->assertSame(['payment-methods'], $answer->unretrieved_sources);
        $this->assertSame(['pay-an-unpaid-trip', 'pay-with-cash', 'payment-methods'], $answer->named_sources);
        $this->assertFalse($answer->no_answer);
    }

    /**
     * A caller that gives a reader and no turn gets no source: a source is shown only when the turn retrieved it.
     */
    #[Test]
    public function with_a_reader_and_no_turn_no_source_is_shown(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip']);

        $answer = AnswerData::fromAgentResponse($this->agentResponse("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]"), 5, Channel::UserApp);

        $this->assertSame([], $answer->sources);
        $this->assertSame(['pay-an-unpaid-trip'], $answer->unretrieved_sources);
    }

    #[Test]
    public function the_marker_of_a_refusal_becomes_the_flag_and_a_refusal_has_no_source(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip']);
        $turn = TurnArticles::ofRetrieved($this->retrieved());

        $answer = AnswerData::fromAgentResponse($this->agentResponse("I do not have information about tips.\n[SOURCE: pay-an-unpaid-trip]\n[NO_ANSWER]"), 5, Channel::UserApp, $turn);

        $this->assertSame('I do not have information about tips.', $answer->text);
        $this->assertTrue($answer->no_answer);
        $this->assertSame([], $answer->sources);
        $this->assertSame(['pay-an-unpaid-trip'], $answer->named_sources);
    }

    /**
     * A draft answer is for an admin. It has no refusal: the marker stays in the text, as each other marker does.
     */
    #[Test]
    public function without_a_reader_a_marker_of_a_refusal_stays_in_the_text_and_sets_no_flag(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse("I do not have information about tips.\n[NO_ANSWER]"), 5);

        $this->assertSame("I do not have information about tips.\n[NO_ANSWER]", $answer->text);
        $this->assertFalse($answer->no_answer);
    }

    /**
     * An admin reads a draft answer with its markers, and removes them before the answer is sent.
     */
    #[Test]
    public function without_a_reader_the_text_keeps_its_source_lines_and_has_no_source(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]"), 5);

        $this->assertSame("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]", $answer->text);
        $this->assertSame([], $answer->sources);
        $this->assertSame([], $answer->unknown_sources);
    }
}
