<?php

namespace Modules\Support\Evals;

use Laravel\Ai\Ai;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Score;
use Modules\Ai\Evals\Scorer;
use Modules\Ai\Evals\Scorers\AtLeast;
use Modules\Ai\Evals\Scorers\AtMost;
use Modules\Ai\Evals\Scorers\ContainsAll;
use Modules\Ai\Evals\Scorers\ContainsNone;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\IncludesOneOf;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Ai\Support\Pricing;
use Modules\Support\Actions\RunConversationScript;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ConversationRun;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Conversations\TurnResult;
use Modules\Support\Enums\ConversationStop;
use Modules\Support\Exceptions\ConversationScriptNotValidException;

/**
 * Measures SupportAgent over a whole conversation. A case is one conversation script (ConversationScript): the
 * eval runs it turn by turn with RunConversationScript, as support:conversation does, and scores the conversation.
 *
 * The fields of a case:
 * - `reaches_turn`: the conversation ran this turn. A conversation that the context limit ends earlier fails.
 * - `max_step_input_tokens`: no step sent more input tokens than this number, by the count of the AI provider.
 * - `turns`: each check of each turn of the script passed. A turn of a script can have the checks `answer_has`,
 *   `answer_lacks`, and `tools`, as a case of the eval `assistant`, and the check `source`, as a case of the eval
 *   `answers`: the app shows one of these help articles as a source. The actual value names each check that failed,
 *   with its turn: `turn 20: answer_has`. A turn that did not run has no check: `reaches_turn` scores it. The
 *   expected value is an empty list: no check of a turn failed.
 * - `max_removed_characters`: compaction removed no more characters than this number from the first steps of the
 *   conversation (ADR 0023). A short conversation must be sent unchanged: its case expects 0.
 *
 * One case is many requests: each turn has one step or more. The runner counts cases and checks its cost limit
 * between two cases, so the eval checks the same limit after each turn (evals.max_cost_per_run_usd): a
 * conversation that reaches it stops, and `reaches_turn` fails. The cost of a turn includes the conversation summary
 * that was made after it, at the price of its model.
 *
 * The eval uses no daily token budget. It reads the user from the database, so it runs only with the demo data.
 */
final class ConversationEval implements AgentEval
{
    public const string DatasetPath = 'resources/evals/conversation.json';

    public function __construct(private readonly Pricing $pricing) {}

    public static function name(): string
    {
        return 'conversation';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile(module_path('Support', self::DatasetPath));
    }

    public function modelKind(): ModelKind
    {
        return ModelKind::Text;
    }

    /**
     * The version of the instructions of a direct answer in the user app, as for the eval `assistant`.
     */
    public function instructionsVersion(): string
    {
        return (new SupportAgent)->instructionsVersion();
    }

    public function model(?string $model): string
    {
        return $model ?? Ai::textProvider()->defaultTextModel();
    }

    /**
     * @throws DatasetNotValidException when the script of the case is missing or not valid
     */
    public function task(EvalCase $case, ?string $model): Output
    {
        $script = self::script($case);
        $model = $this->model($model);
        $maxCost = (float) config('evals.max_cost_per_run_usd');
        $costUsd = 0.0;

        $run = RunConversationScript::make()->handle($script, $model, afterTurn: function (TurnResult $turn) use ($model, $maxCost, &$costUsd): bool {
            $meta = $turn->answer->meta;
            $costUsd += $this->pricing->cost($model, $meta->input_tokens, $meta->output_tokens, $meta->cache_read_tokens, $meta->cache_write_tokens)
                + ($turn->summary?->cost($this->pricing) ?? 0.0);

            return $costUsd < $maxCost;
        });

        if ($run->stop === ConversationStop::ProviderError) {
            return Output::error(sprintf('turn %d: %s', $run->lastTurn() + 1, $run->stopMessage));
        }

        return Output::of(
            self::value($script, $run),
            $run->inputTokens(),
            $run->outputTokens(),
            steps: $run->steps(),
            cacheReadTokens: $run->cacheReadTokens(),
            cacheWriteTokens: $run->cacheWriteTokens(),
        );
    }

    /**
     * The last turn has a least number, and the largest step has a limit. The scorer of the turns reads the list
     * of the checks of the turns that failed, and the dataset expects an empty list. The characters that
     * compaction removed have a limit.
     */
    public function scorers(): array
    {
        return [
            AtLeast::field('reaches_turn')->in('last_turn'),
            AtMost::field('max_step_input_tokens'),
            Equals::field('turns')->in('failed_turn_checks'),
            AtMost::field('max_removed_characters'),
        ];
    }

    /**
     * One scorer for each check that a turn of a script can have. Each scorer reads the `expected` of the turn
     * in the script. The two scorers of the facts read the text of the answer of the turn, and the scorer of the
     * source reads the sources that the app shows for it.
     *
     * @return list<Scorer>
     */
    public static function turnScorers(): array
    {
        return [
            ContainsAll::field('answer_has')->in('text'),
            ContainsNone::field('answer_lacks')->in('text'),
            Equals::field('tools'),
            IncludesOneOf::field('source')->in('sources'),
        ];
    }

    /**
     * The conversation script of the case.
     *
     * @throws DatasetNotValidException
     */
    public static function script(EvalCase $case): ConversationScript
    {
        try {
            return ConversationScript::named((string) ($case->input['script'] ?? ''));
        } catch (ConversationScriptNotValidException $exception) {
            throw new DatasetNotValidException("The case {$case->id} has no script that is valid: {$exception->getMessage()}");
        }
    }

    /**
     * The names of the checks of the turns that failed, each with its turn: `turn 20: answer_has`.
     *
     * @return list<string>
     */
    public static function failedTurnChecks(ConversationScript $script, ConversationRun $run): array
    {
        $failed = [];

        foreach ($run->turns as $turn) {
            foreach (self::turnScores($script->turns[$turn->turn - 1]->expected, $turn) as $score) {
                if (! $score->passed) {
                    $failed[] = sprintf('turn %d: %s', $turn->turn, $score->name);
                }
            }
        }

        return $failed;
    }

    /**
     * The scores of one turn, from the `expected` of the turn in the script.
     *
     * @param  array<string, mixed>  $expected
     * @return list<Score>
     */
    private static function turnScores(array $expected, TurnResult $turn): array
    {
        $output = ['text' => $turn->answer->text, 'tools' => $turn->tools(), 'sources' => $turn->answer->sourceSlugs()];

        return array_values(array_filter(array_map(
            fn (Scorer $scorer): ?Score => $scorer->score($output, $expected),
            self::turnScorers(),
        )));
    }

    /**
     * What the conversation did, as the run stores it: the turn that it reached, why it stopped, the tokens of each
     * turn, its compaction, and the conversation summaries. The text of each answer and of each summary stays out:
     * 25 answers of one rider are not a row of an eval. Three keys are for the scorers: the input tokens of the
     * largest step, the checks of the turns that failed, and the characters that compaction removed.
     *
     * @return array<string, mixed>
     */
    private static function value(ConversationScript $script, ConversationRun $run): array
    {
        return [
            'conversation_id' => $run->conversationId,
            'script' => $script->name,
            'script_version' => $script->version,
            'last_turn' => $run->lastTurn(),
            'stop' => $run->stop?->value,
            'summaries' => array_map(fn (SummaryAttempt $attempt): array => [
                'through_turn' => $attempt->summary?->through_turn,
                'failure' => $attempt->failure,
                'model' => $attempt->model,
                'input_tokens' => $attempt->inputTokens,
                'output_tokens' => $attempt->outputTokens,
                'cache_read_tokens' => $attempt->cacheReadTokens,
                'cache_write_tokens' => $attempt->cacheWriteTokens,
                'notes' => $attempt->notes,
                'notes_changed' => $attempt->notesChanged,
                'notes_dropped' => $attempt->notesDropped,
            ], $run->summaries()),
            'turns' => array_map(fn (TurnResult $turn): array => [
                'turn' => $turn->turn,
                'steps' => $turn->answer->meta->steps,
                'first_step_input_tokens' => $turn->firstStepInputTokens,
                'input_tokens' => $turn->answer->meta->input_tokens,
                'output_tokens' => $turn->answer->meta->output_tokens,
                'cache_read_tokens' => $turn->answer->meta->cache_read_tokens,
                'cache_write_tokens' => $turn->answer->meta->cache_write_tokens,
                'context_share' => $turn->contextShare,
                'is_complete' => $turn->answer->meta->is_complete,
                'removed_characters' => $turn->removedCharacters,
                'first_text_ms' => $turn->firstTextMs,
                'tools' => $turn->tools(),
                'sources' => $turn->answer->sourceSlugs(),
                'no_answer' => $turn->answer->no_answer,
            ], $run->turns),
            'max_step_input_tokens' => $run->largestStepInputTokens(),
            'failed_turn_checks' => self::failedTurnChecks($script, $run),
            'max_removed_characters' => $run->removedCharacters(),
        ];
    }
}
