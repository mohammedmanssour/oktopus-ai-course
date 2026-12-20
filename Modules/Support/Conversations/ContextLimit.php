<?php

namespace Modules\Support\Conversations;

use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Step;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Exceptions\ConversationFullException;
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
     * True when the context is above the soft threshold: the client warns the user that the conversation ends soon.
     */
    public static function isAlmostFull(float $share): bool
    {
        return $share >= (float) config('support.conversations.warn_at');
    }
}
