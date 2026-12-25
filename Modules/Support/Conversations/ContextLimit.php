<?php

namespace Modules\Support\Conversations;

use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Step;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Exceptions\ConversationFullException;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * The context limit of a conversation (ADR 0022): the most input tokens of one step that Oktopus permits
 * (`support.conversations.context_limit`), with two thresholds.
 *
 * - The hard threshold is the limit. A turn whose first step is above it gets no request to the AI provider:
 *   check() throws ConversationFullException before the stream starts.
 * - The soft threshold is a share of the limit (`support.conversations.warn_at`). Above it, the conversation
 *   continues, and the client gets a warning with the answer (isAlmostFull()).
 *
 * Before a turn, the size is an estimate from the characters of the first step (ContextEstimate): the AI provider
 * counts the tokens only after the step. The estimate measures the history after compaction (SupportAgent::
 * compaction()), as the first step sends it. After a turn, the size is a real count (shareAfter()).
 *
 * A client that loads a conversation gets the same state before its next turn (stateBefore()): the estimate with an
 * empty question. A question adds its own text, up to 1,000 characters.
 *
 * The limit has room for the help articles of a turn (ADR 0034 and ADR 0043). The prompt of a question holds its block,
 * so check() counts it. Before the question is known, an estimate reserves the budget of a turn: the block and the
 * results of the searches (estimateBeforeQuestion()). It is for the state for a client, and for the threshold of a
 * conversation summary. Without the reserve, the summary keeps the history near the limit, and the articles of the
 * next question make the conversation full.
 */
final class ContextLimit
{
    /**
     * The most input tokens of one step.
     */
    public static function tokens(): int
    {
        return (int) config('support.conversations.context_limit');
    }

    /**
     * The estimated input tokens of the first step of the next turn of a direct answer: the instructions and the
     * tool definitions of the channel, the history of the conversation after compaction, and the prompt.
     */
    public static function estimate(?User $user, Channel $channel, string $prompt, ?Conversation $conversation = null): int
    {
        $agent = new SupportAgent($user, $channel, SupportTask::Answer);

        if ($conversation !== null) {
            $agent->continues($conversation);
        }

        return ContextEstimate::tokens(ContextSizes::measure(
            $agent->instructions(),
            [...$agent->tools()],
            $agent->compaction()->compact([...($conversation === null ? [] : $conversation->history), new UserMessage($prompt)]),
        ));
    }

    /**
     * The estimate of the first step of the next turn, before its question is known: the estimate with this prompt,
     * and the most tokens that the help articles of a turn can add (RetrieveHelpArticles::reservedTokens()).
     */
    public static function estimateBeforeQuestion(?User $user, Channel $channel, string $prompt, ?Conversation $conversation = null): int
    {
        return self::estimate($user, $channel, $prompt, $conversation) + RetrieveHelpArticles::reservedTokens();
    }

    /**
     * Refuses a turn whose first step is above the limit.
     *
     * @throws ConversationFullException
     */
    public static function check(?User $user, Channel $channel, string $prompt, ?Conversation $conversation = null): void
    {
        if (self::estimate($user, $channel, $prompt, $conversation) > self::tokens()) {
            throw new ConversationFullException;
        }
    }

    /**
     * The share of the limit that the context uses after a run: the input tokens of its last step plus the tokens
     * of its answer, as the AI provider counted them. The next turn sends all of them again. It can be above 1.
     */
    public static function shareAfter(AgentResponse $response): float
    {
        /** @var ?Step $last */
        $last = $response->steps->last();

        return $last === null ? 0.0 : round(($last->usage->inputTokens + $last->usage->outputTokens) / self::tokens(), 2);
    }

    /**
     * The state of a stored conversation before its next turn, for a client that loads it: the estimated share of
     * the limit, the warning, and the full state. A full conversation can be read. It cannot continue. The estimate
     * reserves the budget of the help articles, so a conversation that is not full here is not full for its next question.
     *
     * @return array{contextShare: float, isAlmostFull: bool, isFull: bool}
     */
    public static function stateBefore(User $user, Channel $channel, Conversation $conversation): array
    {
        $prompt = QuestionPrompt::for('', $user->now(), ReadUserState::make()->handle($user, $channel), channel: $channel);
        $estimate = self::estimateBeforeQuestion($user, $channel, $prompt, $conversation);
        $share = round($estimate / self::tokens(), 2);

        return ['contextShare' => $share, 'isAlmostFull' => self::isAlmostFull($share), 'isFull' => $estimate > self::tokens()];
    }

    /**
     * True when the context is above the soft threshold: the client warns the user that the conversation ends soon.
     */
    public static function isAlmostFull(float $share): bool
    {
        return $share >= (float) config('support.conversations.warn_at');
    }
}
