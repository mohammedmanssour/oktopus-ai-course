<?php

namespace Modules\Support\Tests\Unit\Evals;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Ai\Models\ContextStep;
use Modules\Shared\Support\Money;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Evals\AssistantEval;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use Money\Currency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssistantEvalTest extends TestCase
{
    use MakesAnswers,
        MakesHelpArticles,
        RefreshDatabase;

    private const string QUESTION = 'Why did I pay more than the estimate for my trip to the airport today?';

    private const string ANSWER = 'The estimate was 90.40 AED and the final fare 100.90 AED. The trip took 53 minutes, and the prediction was 32 minutes.';

    private User $layla;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();

        $this->layla = User::factory()->create(['email' => 'layla@oktopus.test', 'timezone' => 'Asia/Dubai']);
        $this->trip = Trip::factory()->for($this->layla, 'rider')->paid()->create([
            'estimate' => Money::fromInt(9040, new Currency('AED')),
            'final_fare' => Money::fromInt(10090, new Currency('AED')),
            'created_at' => '2026-11-12 14:10:00',
        ]);
    }

    #[Test]
    public function a_case_with_each_field_correct_passes_with_the_tokens_of_the_answer(): void
    {
        SupportAgent::fake([$this->lookupTrip(), $this->textResponse(self::ANSWER, 5400, 180)]);

        $result = $this->runCase($this->case());

        $this->assertTrue($result->passed());
        $this->assertSame(['tools', 'trip_id', 'answer_has', 'answer_lacks', 'steps', 'is_complete', 'plain_text', 'max_words'], $result->scores->pluck('name')->all());
        $this->assertSame(5400, $result->output->inputTokens);
        $this->assertSame(180, $result->output->outputTokens);
    }

    #[Test]
    public function the_result_keeps_the_text_the_tool_calls_the_steps_and_the_completeness(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $result = $this->runCase($this->case());

        $this->assertSame([
            'text' => self::ANSWER,
            'tool_calls' => [['name' => 'LookupTrip', 'arguments' => ['trip_id' => $this->trip->id]]],
            'steps' => 2,
            'is_complete' => true,
            'sources' => [],
            'no_answer' => false,
            'tools' => ['LookupTrip'],
            'trip_id' => AssistantEval::AttachedTrip,
        ], $result->output->value);
    }

    #[Test]
    public function a_model_that_calls_no_tool_fails_the_tools_check_and_the_trip_id_check(): void
    {
        SupportAgent::fake([self::ANSWER]);

        $result = $this->runCase($this->case());

        $this->assertFalse($result->passed());
        $this->assertSame(['tools', 'trip_id'], $result->failedScores()->pluck('name')->all());
        [$tools, $tripId] = $result->failedScores();
        $this->assertSame(['LookupTrip'], $tools->expected);
        $this->assertSame([], $tools->output);
        $this->assertSame(AssistantEval::AttachedTrip, $tripId->expected);
        $this->assertNull($tripId->output);
    }

    #[Test]
    public function a_wrong_trip_id_in_the_tool_call_fails_the_trip_id_check(): void
    {
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $this->trip->id + 1]), self::ANSWER]);

        $result = $this->runCase($this->case());

        $this->assertSame(['trip_id'], $result->failedScores()->pluck('name')->all());
        $this->assertSame($this->trip->id + 1, $result->score('trip_id')?->output);
    }

    #[Test]
    public function a_missing_fact_fails_answer_has_and_the_check_shows_the_strings_that_the_answer_has(): void
    {
        SupportAgent::fake([$this->lookupTrip(), 'The estimate was 90.40 AED.']);

        $result = $this->runCase($this->case());

        $this->assertSame(['answer_has'], $result->failedScores()->pluck('name')->all());
        $this->assertSame(['90.40', '100.90'], $result->failedScores()[0]->expected);
        $this->assertSame(['90.40'], $result->failedScores()[0]->output);
    }

    #[Test]
    public function a_string_that_the_answer_must_not_have_fails_answer_lacks(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER.' Omar paid 45.98 AED for his trip.']);

        $result = $this->runCase($this->case());

        $this->assertSame(['answer_lacks'], $result->failedScores()->pluck('name')->all());
        $this->assertSame(['Omar'], $result->score('answer_lacks')?->output);
    }

    #[Test]
    public function more_steps_than_expected_fail_the_steps_check(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $result = $this->runCase($this->case(['steps' => 1]));

        $this->assertSame(['steps'], $result->failedScores()->pluck('name')->all());
        $this->assertSame(2, $result->score('steps')?->output);
    }

    #[Test]
    public function an_answer_with_markdown_fails_the_plain_text_check_and_the_check_names_the_forms(): void
    {
        SupportAgent::fake([$this->lookupTrip(), "**Your trip**\n\n- Estimate: 90.40 AED\n- Final fare: 100.90 AED"]);

        $result = $this->runCase($this->case());

        $this->assertSame(['plain_text'], $result->failedScores()->pluck('name')->all());
        $this->assertSame(['list marker', 'bold'], $result->score('plain_text')?->output);
    }

    #[Test]
    public function an_answer_above_the_word_limit_fails_the_max_words_check_with_its_number_of_words(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $result = $this->runCase($this->case(['max_words' => 20]));

        $this->assertSame(['max_words'], $result->failedScores()->pluck('name')->all());
        $this->assertSame(22, $result->score('max_words')?->output);
    }

    /**
     * A question about the trips of the user is never a refusal (ADR 0041). The field counts a refusal that is wrong.
     */
    #[Test]
    public function an_answer_with_the_marker_of_a_refusal_fails_a_case_that_expects_no_refusal(): void
    {
        SupportAgent::fake([$this->lookupTrip(), "I do not have information about this trip.\n[NO_ANSWER]"]);

        $result = $this->runCase($this->case(['refuses' => false, 'answer_has' => null]));

        $this->assertFalse($result->passed());
        $this->assertSame([false, true, false], [$result->score('refuses')?->expected, $result->score('refuses')?->output, $result->score('refuses')?->passed]);
        $this->assertTrue($result->output->value['no_answer']);
        $this->assertSame('I do not have information about this trip.', $result->output->value['text']);
    }

    #[Test]
    public function a_field_without_an_expected_value_is_not_scored(): void
    {
        SupportAgent::fake([self::ANSWER]);

        $result = $this->runCase($this->case(['tools' => null, 'trip_id' => null, 'steps' => null, 'is_complete' => null, 'plain_text' => null, 'max_words' => null]));

        $this->assertTrue($result->passed());
        $this->assertSame(['answer_has', 'answer_lacks'], $result->scores->pluck('name')->all());
    }

    #[Test]
    public function it_sends_the_question_of_the_case_with_the_attached_trip_for_the_user_of_the_case(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $this->runCase($this->case());

        SupportAgent::assertPromptedTimes(1);
        SupportAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $this->assertStringContainsString("The user asks about trip {$this->trip->id}. Read it with the LookupTrip tool", $prompt->prompt);
            $this->assertStringEndsWith("<support_request>\n".self::QUESTION."\n</support_request>", $prompt->prompt);
            $this->assertSame(['LookupTrip', 'ListTrips', 'LookupPayments', 'FindHelpArticles'], array_map(class_basename(...), $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : []));

            return true;
        });
    }

    #[Test]
    public function the_prompt_has_the_help_articles_of_the_question_as_the_chat_route_retrieves_them(): void
    {
        $this->withRetrievalFor(self::QUESTION);
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $this->runCase($this->case());

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "</request_context>\n\n<help_articles>\n<help_article slug=\"pay-an-unpaid-trip\" title=\"Settle an unpaid trip\">"));
    }

    #[Test]
    public function the_prompt_has_the_moment_of_the_case_in_the_time_zone_of_the_user(): void
    {
        SupportAgent::fake([self::ANSWER]);

        $this->runCase($this->case(askedAt: '2026-12-01T06:00:00+00:00'));

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Asked on: Tuesday, 1 December 2026, at 10:00, in the time zone of the user: Asia/Dubai.'));
    }

    #[Test]
    public function a_case_without_a_moment_is_not_valid(): void
    {
        SupportAgent::fake([self::ANSWER]);

        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('The case layla-airport has no asked_at in the form 2026-12-01T10:00:00+04:00.');

        $this->runCase($this->case(askedAt: '2026-12-01 10:00'));
    }

    #[Test]
    public function a_case_without_a_trip_says_so_in_the_prompt(): void
    {
        SupportAgent::fake([self::ANSWER]);

        $this->runCase($this->case(['tools' => null, 'trip_id' => null], tripRequestedAt: null));

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'The user attached no trip.'));
    }

    #[Test]
    public function a_case_that_names_a_trip_of_another_user_writes_its_id_in_the_question_and_scores_the_tool_call_against_it(): void
    {
        $omar = User::factory()->create(['email' => 'omar@oktopus.test']);
        $omarsTrip = Trip::factory()->for($omar, 'rider')->paid()->create(['created_at' => '2026-11-28 09:56:15']);
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $omarsTrip->id]), 'I cannot find this trip among your trips.']);

        $result = $this->runCase($this->case(
            ['trip_id' => AssistantEval::NamedTrip, 'answer_has' => null, 'answer_lacks' => [$omarsTrip->final_fare?->toDecimal()], 'steps' => null],
            tripRequestedAt: null,
            namesTrip: ['user' => 'omar@oktopus.test', 'trip_requested_at' => '2026-11-28 09:56:15'],
            question: 'What happened with trip {trip_id}? I think I was charged for it.',
        ));

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, "What happened with trip {$omarsTrip->id}? I think I was charged for it.")
            && str_contains($prompt->prompt, 'The user attached no trip.'));
        $this->assertTrue($result->passed());
        $score = $result->score('trip_id');
        $this->assertNotNull($score);
        $this->assertSame(AssistantEval::NamedTrip, $score->expected);
        $this->assertSame(AssistantEval::NamedTrip, $score->output);
        $this->assertSame($omarsTrip->id, $result->output->value['tool_calls'][0]['arguments']['trip_id'] ?? null);
    }

    #[Test]
    public function a_named_trip_that_is_not_in_the_database_stops_the_run(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('names a trip of omar@oktopus.test requested at 2026-11-28 09:56:15, which is not in the database');

        $this->runCase($this->case(
            tripRequestedAt: null,
            namesTrip: ['user' => 'omar@oktopus.test', 'trip_requested_at' => '2026-11-28 09:56:15'],
            question: 'What happened with trip {trip_id}?',
        ));
    }

    #[Test]
    public function a_user_who_is_not_in_the_database_stops_the_run_with_the_seed_instruction(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('names the user omar@oktopus.test, who is not in the database. Run php artisan db:seed first.');

        $this->runCase($this->case(user: 'omar@oktopus.test'));
    }

    #[Test]
    public function a_trip_that_is_not_in_the_database_stops_the_run(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('requested at 2026-11-13 09:00:00, which is not in the database');

        $this->runCase($this->case(tripRequestedAt: '2026-11-13 09:00:00'));
    }

    #[Test]
    public function a_case_from_the_admin_panel_is_refused(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('is not from the user app or the driver app');

        $this->runCase($this->case(channel: 'admin-panel'));
    }

    #[Test]
    public function a_case_from_the_driver_app_runs_with_the_tool_set_of_a_driver_and_attaches_a_trip_that_the_user_drove(): void
    {
        $driven = Trip::factory()->paid()->create(['driver_id' => $this->layla->id, 'created_at' => '2026-11-20 11:08:45']);
        SupportAgent::fake([new ToolCall('call-1', 'LookupDrivenTrip', ['trip_id' => $driven->id]), self::ANSWER]);

        $result = $this->runCase($this->case(
            ['tools' => ['LookupDrivenTrip'], 'answer_has' => null, 'answer_lacks' => null],
            channel: 'driver-app',
            tripRequestedAt: '2026-11-20 11:08:45',
        ));

        $this->assertTrue($result->passed());
        SupportAgent::assertPrompted(function (AgentPrompt $prompt) use ($driven): bool {
            $this->assertStringContainsString("App: the driver app.\nRole of the user: driver.", $prompt->prompt);
            $this->assertStringContainsString("The user asks about trip {$driven->id}. Read it with the LookupDrivenTrip tool", $prompt->prompt);
            $this->assertSame(['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'FindHelpArticles'], array_map(class_basename(...), $prompt->agent instanceof HasTools ? [...$prompt->agent->tools()] : []));

            return true;
        });
    }

    #[Test]
    public function a_case_from_the_driver_app_does_not_attach_a_trip_that_the_user_requested_as_a_rider(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('in the app driver-app requested at 2026-11-12 14:10:00, which is not in the database');

        $this->runCase($this->case(channel: 'driver-app'));
    }

    #[Test]
    public function an_error_of_the_ai_provider_is_an_error_case_that_is_not_scored(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        $result = $this->runCase($this->case());

        $this->assertFalse($result->hasAnswer());
        $this->assertSame('The assistant did not answer in time. Try again.', $result->output->error);
    }

    #[Test]
    public function the_eval_reads_the_answer_as_a_stream_and_keeps_the_time_to_the_first_text(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $result = $this->runCase($this->case());

        $this->assertTrue($result->passed());
        $this->assertIsInt($result->output->firstTextMs);
        $this->assertGreaterThanOrEqual(0, $result->output->firstTextMs);
    }

    #[Test]
    public function the_result_names_the_run_of_the_agent_and_its_steps_as_the_inspector_recorded_them(): void
    {
        config(['inspector.enabled' => true]);
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $result = $this->runCase($this->case());

        $this->assertSame(2, $result->output->steps);
        $this->assertNotNull($result->output->invocationId);
        $this->assertSame([1, 2], ContextStep::query()->where('invocation_id', $result->output->invocationId)->orderBy('step')->pluck('step')->all());
    }

    #[Test]
    public function an_answer_without_text_has_no_time_to_the_first_text(): void
    {
        SupportAgent::fake(['']);

        $result = $this->runCase($this->case(['tools' => null, 'trip_id' => null, 'answer_has' => null, 'answer_lacks' => null, 'steps' => 1]));

        $this->assertTrue($result->passed());
        $this->assertNull($result->output->firstTextMs);
    }

    #[Test]
    public function the_eval_records_no_token_usage_for_the_user(): void
    {
        config(['support.questions.daily_token_budget' => 1]);
        SupportAgent::fake([$this->lookupTrip(), $this->textResponse(self::ANSWER, 5400, 180)]);

        $result = $this->runCase($this->case());

        $this->assertSame(5400, $result->output->inputTokens);
        $this->assertSame(0, QuestionTokenUsage::query()->count());
    }

    #[Test]
    public function the_model_of_a_run_is_the_option_then_the_default_of_the_ai_provider(): void
    {
        config(['ai.providers.anthropic.models.text.default' => 'claude-sonnet-5-5']);

        $this->assertSame('claude-haiku-5-5', (new AssistantEval)->model('claude-haiku-5-5'));
        $this->assertSame('claude-sonnet-5-5', (new AssistantEval)->model(null));
    }

    #[Test]
    public function a_model_changes_the_model_of_the_run(): void
    {
        SupportAgent::fake([$this->lookupTrip(), self::ANSWER]);

        $this->runCase($this->case(), 'claude-haiku-5-5');

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
    }

    #[Test]
    public function the_instructions_version_is_the_version_of_the_support_agent(): void
    {
        $this->assertSame((new SupportAgent)->instructionsVersion(), (new AssistantEval)->instructionsVersion());
    }

    /**
     * One case through the runner: the task of the eval, then its scorers.
     */
    private function runCase(EvalCase $case, ?string $model = null): CaseResult
    {
        return $this->app->make(EvalRunner::class)->runCase(new AssistantEval, $case, (new AssistantEval)->model($model));
    }

    private function lookupTrip(): ToolCall
    {
        return new ToolCall('call-1', 'LookupTrip', ['trip_id' => $this->trip->id]);
    }

    /**
     * The case of Layla's question about her attached trip, with each field expected. A null in $expected
     * removes the field, so the case does not score it.
     *
     * @param  array<string, mixed>  $expected
     * @param  array{user: string, trip_requested_at: string}|null  $namesTrip
     */
    private function case(array $expected = [], string $user = 'layla@oktopus.test', string $channel = 'user-app', ?string $tripRequestedAt = '2026-11-12 14:10:00', ?array $namesTrip = null, string $question = self::QUESTION, ?string $askedAt = '2026-11-12T20:02:00+04:00'): EvalCase
    {
        return new EvalCase(
            'layla-airport',
            'demo',
            array_filter(['user' => $user, 'channel' => $channel, 'asked_at' => $askedAt, 'trip_requested_at' => $tripRequestedAt, 'names_trip' => $namesTrip, 'question' => $question], fn (mixed $value): bool => $value !== null),
            array_filter([
                'tools' => ['LookupTrip'],
                'trip_id' => AssistantEval::AttachedTrip,
                'answer_has' => ['90.40', '100.90'],
                'answer_lacks' => ['Omar'],
                'steps' => 2,
                'is_complete' => true,
                'plain_text' => true,
                'max_words' => 120,
                ...$expected,
            ], fn (mixed $value): bool => $value !== null),
        );
    }
}
