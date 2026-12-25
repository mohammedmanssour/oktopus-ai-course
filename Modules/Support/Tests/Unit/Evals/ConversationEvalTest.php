<?php

namespace Modules\Support\Tests\Unit\Evals;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\EvalRegistry;
use Modules\Ai\Evals\EvalRunner;
use Modules\Ai\Evals\Scorer;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Support\Actions\RunConversationScript;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Evals\ConversationEval;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Unit\Conversations\ConversationScriptTest;
use Modules\Trips\Models\Trip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConversationEvalTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    private User $omar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->omar = User::factory()->create(['email' => 'omar@oktopus.test', 'timezone' => 'Asia/Dubai']);
        ConversationSummaryAgent::fake(fn (): array => ['notes' => [], 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about the trips.']);
    }

    #[Test]
    public function it_is_registered_with_its_name_and_its_fields(): void
    {
        $eval = app(EvalRegistry::class)->find('conversation');

        $this->assertInstanceOf(ConversationEval::class, $eval);
        $this->assertSame(['reaches_turn', 'max_step_input_tokens', 'turns', 'max_removed_characters'], array_map(fn (Scorer $scorer): string => $scorer->name(), $eval->scorers()));
        $this->assertSame((new SupportAgent)->instructionsVersion(), $eval->instructionsVersion());
    }

    #[Test]
    public function a_conversation_that_reaches_its_last_turn_below_the_limit_passes_with_the_tokens_of_each_turn(): void
    {
        // A limit that the 25 short turns of this test fill enough for a summary.
        config(['support.conversations.context_limit' => 14500]);
        SupportAgent::fake(fn (): object => $this->textResponse(self::AnswerText, 5400, 180));

        $result = $this->runCase($this->case(['reaches_turn' => 25, 'max_step_input_tokens' => 12000]));

        $this->assertTrue($result->passed());
        $this->assertSame(['reaches_turn', 'max_step_input_tokens'], $result->scores->pluck('name')->all());
        $this->assertSame([25 * 5400, 25 * 180, 25], [$result->output->inputTokens, $result->output->outputTokens, $result->output->steps]);
        $this->assertNull($result->output->invocationId);
        $this->assertSame(['conversation_id', 'script', 'script_version', 'last_turn', 'stop', 'summaries', 'turns', 'max_step_input_tokens', 'failed_turn_checks', 'max_removed_characters'], array_keys((array) $result->output->value));
        $this->assertSame(['omar-long', 25, null], [$result->output->value['script'], $result->output->value['last_turn'], $result->output->value['stop']]);
        $this->assertSame(
            ['turn' => 25, 'steps' => 1, 'first_step_input_tokens' => 5400, 'input_tokens' => 5400, 'output_tokens' => 180, 'cache_read_tokens' => null, 'cache_write_tokens' => null, 'context_share' => 0.38, 'is_complete' => true, 'tools' => [], 'sources' => [], 'no_answer' => false],
            array_diff_key($result->output->value['turns'][24], ['removed_characters' => true, 'first_text_ms' => true]),
        );
        // The answers have no tool result, and the stored history starts after the newest summary: nothing to remove.
        $this->assertSame([0, 0], [$result->output->value['turns'][3]['removed_characters'], $result->output->value['turns'][24]['removed_characters']]);
        $this->assertNotSame([], $result->output->value['summaries']);
        $this->assertSame(['through_turn', 'failure', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'notes', 'notes_changed', 'notes_dropped'], array_keys($result->output->value['summaries'][0]));
        $this->assertSame(0, QuestionTokenUsage::usedToday($this->omar));
    }

    #[Test]
    public function a_conversation_that_is_full_before_its_last_turn_fails_and_names_the_turn_that_it_reached(): void
    {
        // No summary: the history grows until the conversation is full.
        config(['support.conversations.context_limit' => 9500, 'support.conversations.summarize_at' => 2.0]);
        SupportAgent::fake(fn (): object => $this->textResponse(str_repeat('a', 300), 5600, 180));

        $result = $this->runCase($this->case(['reaches_turn' => 25, 'max_step_input_tokens' => 5500]));

        $this->assertFalse($result->passed());
        $this->assertSame('conversation_full', $result->output->value['stop']);
        $this->assertLessThan(25, $result->output->value['last_turn']);
        $this->assertSame([25, $result->output->value['last_turn'], false], [$result->score('reaches_turn')?->expected, $result->score('reaches_turn')?->output, $result->score('reaches_turn')?->passed]);
        $this->assertSame([5500, 5600, false], [$result->score('max_step_input_tokens')?->expected, $result->score('max_step_input_tokens')?->output, $result->score('max_step_input_tokens')?->passed]);
    }

    #[Test]
    public function a_check_of_a_turn_that_fails_fails_the_case_and_names_the_turn(): void
    {
        $script = ConversationScript::fromFile(ConversationScriptTest::ThreeTurns);
        SupportAgent::fake(['The final fare was 46.07 AED.', 'The estimate was 44.98 AED, and the final fare was 46.07 AED.', 'You are welcome.']);

        $run = RunConversationScript::make()->handle($script);

        $this->assertSame(['turn 1: tools', 'turn 2: answer_lacks'], ConversationEval::failedTurnChecks($script, $run));
    }

    #[Test]
    public function a_case_scores_the_checks_of_its_turns_when_it_expects_them(): void
    {
        SupportAgent::fake(fn (): string => self::AnswerText);

        $result = $this->runCase($this->case(['reaches_turn' => 25, 'turns' => []]));

        $this->assertFalse($result->passed());
        $this->assertSame(
            ['turn 20: answer_has', 'turn 21: answer_has', 'turn 22: answer_has', 'turn 23: answer_has', 'turn 24: answer_has', 'turn 25: answer_has'],
            $result->score('turns')?->output,
        );
    }

    #[Test]
    public function a_conversation_that_compaction_changed_fails_a_case_that_expects_no_change(): void
    {
        $trip = Trip::factory()->for($this->omar, 'rider')->paid()->create();
        $turn = [new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), self::AnswerText];
        // No summary: a summary replaces the old turns, and then compaction has no tool result to remove.
        config(['support.conversations.summarize_at' => 2.0]);
        SupportAgent::fake(array_merge(...array_fill(0, 50, $turn)));

        $compacted = $this->runCase($this->case(['max_removed_characters' => 0]));

        // Each turn of the script is a kept turn: compaction changes nothing.
        config(['support.conversations.keep_turns' => 25, 'support.conversations.max_kept_result_characters' => 100000]);
        SupportAgent::fake(array_merge(...array_fill(0, 50, $turn)));
        $unchanged = $this->runCase($this->case(['max_removed_characters' => 0]));

        $this->assertFalse($compacted->score('max_removed_characters')?->passed);
        $this->assertGreaterThan(0, $compacted->score('max_removed_characters')->output);
        $this->assertTrue($unchanged->score('max_removed_characters')?->passed);
    }

    #[Test]
    public function the_conversation_stops_at_the_cost_limit_of_an_eval_run(): void
    {
        config(['evals.max_cost_per_run_usd' => 0.03]);
        SupportAgent::fake(fn (): object => $this->textResponse(self::AnswerText, 5400, 180));

        $result = $this->runCase($this->case(['reaches_turn' => 25]));

        $this->assertSame(['caller', 3], [$result->output->value['stop'], $result->output->value['last_turn']]);
        $this->assertFalse($result->passed());
    }

    #[Test]
    public function an_error_of_the_ai_provider_is_an_error_of_the_case_with_its_turn(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));

        $result = $this->runCase($this->case(['reaches_turn' => 25]));

        $this->assertFalse($result->hasAnswer());
        $this->assertStringStartsWith('turn 1: ', (string) $result->output->error);
    }

    #[Test]
    public function a_case_without_a_script_that_exists_is_not_valid(): void
    {
        $this->expectException(DatasetNotValidException::class);

        $this->runCase(new EvalCase('no-script', 'edge', ['script' => 'no-such-script'], ['reaches_turn' => 2]));
    }

    #[Test]
    public function each_case_of_the_dataset_names_a_script_and_expects_only_fields_that_the_eval_scores(): void
    {
        $scored = array_map(fn (Scorer $scorer): string => $scorer->name(), $this->eval()->scorers());

        foreach ($this->eval()->dataset()->cases as $case) {
            $this->assertSame([], array_diff(array_keys($case->expected), $scored), "{$case->id} expects a field that the eval does not score.");
            $this->assertNotSame([], $case->expected, "{$case->id} scores nothing.");

            $script = ConversationEval::script($case);

            if ($case->hasExpectedValueFor('reaches_turn')) {
                $this->assertIsInt($case->expected['reaches_turn'], $case->id);
                $this->assertLessThanOrEqual(count($script->turns), $case->expected['reaches_turn'], "{$case->id} expects a turn that its script does not have.");
            }

            if ($case->hasExpectedValueFor('max_step_input_tokens')) {
                $this->assertSame((int) config('support.conversations.context_limit'), $case->expected['max_step_input_tokens'], "{$case->id} does not expect the context limit.");
            }

            if ($case->hasExpectedValueFor('turns')) {
                $this->assertSame([], $case->expected['turns'], "{$case->id} does not expect an empty list of failed checks of the turns.");
            }

            if ($case->hasExpectedValueFor('max_removed_characters')) {
                $this->assertIsInt($case->expected['max_removed_characters'], $case->id);
            }
        }
    }

    /**
     * The script expects the source cancel-a-trip in its second turn, and the answers here name no source.
     */
    #[Test]
    public function a_turn_whose_answer_shows_none_of_the_expected_sources_fails(): void
    {
        User::factory()->create(['email' => 'rania@oktopus.test']);
        $script = ConversationScript::fromFile(module_path('Support', 'resources/conversations/rania-if-i-cancel.json'));
        SupportAgent::fake(['The driver pays nothing.', 'You can cancel.']);

        $run = RunConversationScript::make()->handle($script);

        $this->assertContains('turn 2: source', ConversationEval::failedTurnChecks($script, $run));
    }

    private function runCase(EvalCase $case, ?string $model = null): CaseResult
    {
        return $this->app->make(EvalRunner::class)->runCase($this->eval(), $case, $this->eval()->model($model));
    }

    private function eval(): ConversationEval
    {
        return app(ConversationEval::class);
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function case(array $expected): EvalCase
    {
        return new EvalCase('omar-long', 'demo', ['script' => 'omar-long'], $expected);
    }
}
