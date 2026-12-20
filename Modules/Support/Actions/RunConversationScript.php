<?php

namespace Modules\Support\Actions;

use Closure;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\CompactedSteps;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Conversations\ConversationRun;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Conversations\TurnResult;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\ConversationStop;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Exceptions\TokenBudgetExceededException;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use Throwable;

/**
 * Runs a conversation script against the model, turn by turn, and holds the history in memory. Each turn runs as
 * the chat route runs one question: the prompt of QuestionPrompt, the stream of StreamAnswer, the agent with the
 * tool set of the channel, and the step limit. After a turn, the messages of its run go into the history, and the
 * next turn sends them again.
 *
 * Oktopus stores no conversation before Module 9, so the script is the source of a long conversation: a run that
 * a developer can repeat, with the same turns and the same moments.
 *
 * Before each turn, the run checks the context limit, as PrepareQuestion does (ContextLimit, ADR 0022): a turn
 * whose first step is above the limit does not run, and the run ends with the state "conversation full".
 *
 * After each turn, the run makes the conversation summary when one is due (SummarizeConversation, ADR 0023). In the
 * chat, the summary runs after the turn, and a fast user can start the next turn first. Here it runs between two
 * turns, so each replay of a script gets its summaries at the same turns. A summary that fails does not stop the
 * run: the next turn runs with the first stage of compaction.
 *
 * Without the budget, the run uses no daily token budget, as an eval. With the budget, each step counts for the
 * user of the script, and the run checks the budget before each turn, as PrepareQuestion does: the run then ends
 * at the turn that the chat route refuses with a 429.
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
     */
    public function handle(
        ConversationScript $script,
        ?string $model = null,
        ?int $turns = null,
        bool $countBudget = false,
        ?Closure $afterTurn = null,
    ): ConversationRun {
        $user = $script->user();
        $conversation = Conversation::start();
        $scriptTurns = array_slice($script->turns, 0, $turns);
        $results = [];

        foreach ($scriptTurns as $index => $turn) {
            $prompt = QuestionPrompt::for($turn->text, $script->askedAt($index + 1, $user), null, $script->channel);

            try {
                ContextLimit::check($user, $script->channel, $prompt, $conversation);

                if ($countBudget) {
                    PrepareQuestion::checkBudget($user);
                }

                $stream = StreamAnswer::make()
                    ->usingModel($model)
                    ->actingFor($user)
                    ->countingTokensFor($countBudget ? $user : null)
                    ->onChannel($script->channel)
                    ->continuing($conversation)
                    ->handle($prompt);
                $stream->each(fn (): bool => true);
            } catch (ConversationFullException $exception) {
                return new ConversationRun($conversation->id, $results, count($scriptTurns), ConversationStop::Full, $exception->getMessage());
            } catch (TokenBudgetExceededException $exception) {
                return new ConversationRun($conversation->id, $results, count($scriptTurns), ConversationStop::TokenBudget, $exception->getMessage());
            } catch (Throwable $exception) {
                $error = AnswerQuestion::providerError($exception);

                if (! $error instanceof AiProviderTimeoutException && ! $error instanceof AiProviderUnavailableException) {
                    throw $exception;
                }

                return new ConversationRun($conversation->id, $results, count($scriptTurns), ConversationStop::ProviderError, $error->getMessage());
            }

            $response = self::responseOf($stream);
            $conversation = $conversation->after($prompt, $response);

            $results[] = $result = TurnResult::of(
                $index + 1,
                AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps),
                $response->steps,
                ContextLimit::shareAfter($response),
                app(CompactedSteps::class)->removedCharacters($response->invocationId, 0),
                self::summarize($user, $script->channel, $conversation),
            );

            if ($afterTurn !== null && $afterTurn($result) === false && $index + 1 < count($scriptTurns)) {
                return new ConversationRun($conversation->id, $results, count($scriptTurns), ConversationStop::Caller);
            }
        }

        return new ConversationRun($conversation->id, $results, count($scriptTurns));
    }

    /**
     * The conversation summary after a turn, when one is due. An error of the AI provider does not stop the
     * conversation: the log has the conversation and the class of the exception, and the next turn tries again.
     */
    private static function summarize(User $user, Channel $channel, Conversation $conversation): ?SummaryAttempt
    {
        if (! SummarizeConversation::isDue($user, $channel, $conversation)) {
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
