<?php

namespace Modules\Support\Actions;

use Closure;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\CompactedSteps;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\ConversationRun;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Conversations\ScriptTurn;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Conversations\SupportConversationStore;
use Modules\Support\Conversations\TurnResult;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\QuestionData;
use Modules\Support\Enums\ConversationStop;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\HelpArticles\TurnArticles;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Users\Models\User;
use Throwable;

/**
 * Runs a conversation script against the model, turn by turn. Each turn runs through StreamQuestion, the action of
 * the chat route: the checks of PrepareQuestion, the prompt of QuestionPrompt, the agent with the tool set of the
 * channel, and the step limit. So the command and the eval measure the path that a rider uses.
 *
 * The runner holds no history. It starts a stored conversation for the user of the script, and gives the chat
 * route the question and the conversation id of each turn, as a client does. The SDK stores each turn, and the
 * next turn reads the history from the store (ADR 0026). After the run, the runner deletes the conversation with
 * its record (DeleteConversation, ADR 0027), unless the caller keeps it. The rows of the context inspector stay:
 * they have no text.
 *
 * After each turn, the run makes the conversation summary when one is due (SummarizeConversation, ADR 0023). In the
 * chat, the summary runs on the AI queue after the turn, and a fast user can start the next turn first. Here it runs
 * between two turns, so each replay of a script gets its summaries at the same turns. A summary that fails does not
 * stop the run: the next turn runs with the first stage of compaction.
 *
 * Without the budget, the run uses no daily token budget, as an eval. With the budget, each step counts for the
 * user of the script, and the route checks the budget before each turn: the run then ends at the turn that the
 * chat route refuses with a 429.
 *
 * A turn can change the demo data first, such as a payment of the unpaid trip (ScriptChange): the state of a user
 * changes during a real conversation. The runner undoes each change after the run, also after an error, so each run
 * of the script starts from the same data.
 *
 * An error of the AI provider ends the run with the turns that ran. The action throws nothing for it: the result
 * names the reason.
 */
class RunConversationScript
{
    use AsFake,
        AsObject;

    /**
     * @param  ?int  $turns  the most turns of this run, from the start of the script; null for each turn
     * @param  bool  $countBudget  count each step in the daily token budget of the user, and stop at the budget
     * @param  ?Closure(TurnResult): bool  $afterTurn  runs after each turn; the run stops when it returns false
     * @param  bool  $keep  keep the stored conversation after the run
     */
    public function handle(
        ConversationScript $script,
        ?string $model = null,
        ?int $turns = null,
        bool $countBudget = false,
        ?Closure $afterTurn = null,
        bool $keep = false,
    ): ConversationRun {
        $user = $script->user();
        $scriptTurns = array_slice($script->turns, 0, $turns);
        $conversation = StartConversation::make()->handle($user, $script->channel, $scriptTurns[0]->text ?? $script->name);
        $stored = LoadConversation::make()->find($user, $script->channel, $conversation->id);
        $undo = [];

        try {
            return $this->run($script, $stored, $user, $scriptTurns, $model, $countBudget, $afterTurn, $undo);
        } finally {
            foreach (array_reverse($undo) as $undoChange) {
                $undoChange();
            }

            if (! $keep) {
                DeleteConversation::make()->handle($stored);
            }
        }
    }

    /**
     * @param  list<ScriptTurn>  $scriptTurns
     * @param  ?Closure(TurnResult): bool  $afterTurn
     * @param  list<Closure(): void>  $undo  the undo of each change of the demo data that the run made
     */
    private function run(ConversationScript $script, StoredConversation $stored, User $user, array $scriptTurns, ?string $model, bool $countBudget, ?Closure $afterTurn, array &$undo): ConversationRun
    {
        $results = [];

        foreach ($scriptTurns as $index => $turn) {
            if ($turn->before !== null) {
                $undo[] = $turn->before->apply($user);
            }

            $started = hrtime(true);
            $firstTextMs = null;

            try {
                $stream = StreamQuestion::make()->handle(
                    $user,
                    QuestionData::fromArray(['question' => $turn->text, 'conversation_id' => $stored->id]),
                    $script->channel,
                    $script->askedAt($index + 1, $user),
                    $model,
                    $countBudget,
                    queueSummary: false,
                );
                $stream->each(function (object $event) use ($started, &$firstTextMs): bool {
                    if ($firstTextMs === null && $event instanceof TextDelta) {
                        $firstTextMs = intdiv(hrtime(true) - $started, 1_000_000);
                    }

                    return true;
                });
            } catch (ConversationFullException $exception) {
                return new ConversationRun($stored->id, $results, count($scriptTurns), ConversationStop::Full, $exception->getMessage());
            } catch (TokenBudgetExceededException $exception) {
                return new ConversationRun($stored->id, $results, count($scriptTurns), ConversationStop::TokenBudget, $exception->getMessage());
            } catch (Throwable $exception) {
                $error = AnswerQuestion::providerError($exception);

                if (! $error instanceof AiProviderTimeoutException && ! $error instanceof AiProviderUnavailableException) {
                    throw $exception;
                }

                return new ConversationRun($stored->id, $results, count($scriptTurns), ConversationStop::ProviderError, $error->getMessage());
            }

            $response = self::responseOf($stream);

            $results[] = $result = TurnResult::of(
                $index + 1,
                AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps, $script->channel, self::turnOf($response)),
                $response->steps,
                ContextLimit::shareAfter($response),
                app(CompactedSteps::class)->removedCharacters($response->invocationId, 0),
                self::summarize($stored, $user),
                $firstTextMs,
            );

            if ($afterTurn !== null && $afterTurn($result) === false && $index + 1 < count($scriptTurns)) {
                return new ConversationRun($stored->id, $results, count($scriptTurns), ConversationStop::Caller);
            }
        }

        return new ConversationRun($stored->id, $results, count($scriptTurns));
    }

    /**
     * The conversation summary after a turn, when one is due. An error of the AI provider does not stop the
     * conversation: the log has the conversation and the class of the exception, and the next turn tries again.
     */
    private static function summarize(StoredConversation $stored, User $user): ?SummaryAttempt
    {
        $conversation = LoadConversation::make()->handle($stored);

        if (! SummarizeConversation::isDue($user, $stored->channel, $conversation)) {
            return null;
        }

        try {
            return SummarizeConversation::make()->handle($conversation);
        } catch (AiProviderTimeoutException|AiProviderUnavailableException $exception) {
            Log::warning('The conversation summary failed at the AI provider. The conversation continues without it.', [
                'conversation_id' => $conversation->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * The help articles of the turn of a response, from the stored prompt of the turn (ADR 0041) and from the
     * results of its searches (ADR 0042). StreamQuestion retrieved them, and the script gets only the stream, so it
     * reads the record of what the model got.
     */
    private static function turnOf(StreamedAgentResponse $response): TurnArticles
    {
        $prompt = $response->userMessageId === null ? null : app(SupportConversationStore::class)->promptOf($response->userMessageId);

        return TurnArticles::ofStored((string) $prompt, $response->toolResults
            ->filter(fn (ToolResult $result): bool => $result->name === class_basename(FindHelpArticles::class))
            ->map(fn (ToolResult $result): string => $result->text())
            ->values()
            ->all());
    }

    /**
     * The response of a stream that was read to its end. then() on such a stream runs at once, with the whole run.
     */
    private static function responseOf(StreamableAgentResponse $stream): StreamedAgentResponse
    {
        $response = null;

        $stream->then(function (StreamedAgentResponse $streamed) use (&$response): void {
            $response = $streamed;
        });

        return $response ?? throw new LogicException('The stream was not read to its end.');
    }
}
