<?php

namespace Modules\Support\Actions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\Turns;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Conversations\ConversationNote;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Prompts\ConversationSummaryPrompt;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Writes the summary of the old turns of a conversation, checks it, and stores it (ADR 0023). The second stage of
 * compaction: the first stage removes the old tool results, and needs no model.
 *
 * The summary is made in blocks. After a turn, isDue() compares the context of the next turn with the threshold
 * (`support.conversations.summarize_at`). Above it, the action summarizes each turn before the kept turns that the
 * newest summary does not cover, and stores one row. Each later step reads the same text until the next block. A
 * summary in each step costs a request in each step, and its text changes each time.
 *
 * The model writes the notes and the wishes of the new turns only, and the action adds them after the stored ones.
 * The model reads the newest summary, so it does not write a note two times, but it never rewrites it: a model that
 * rewrites a record drops items of it. A wish that the record already has is not added again. The open questions
 * and the text of the new row replace the old ones.
 *
 * Code checks the source of each note against the messages of its turn (CheckConversationNotes, ADR 0024).
 * A note gets the source that its turn proves, or it is dropped. The other parts must have no value that the turns
 * do not have (CheckConversationSummary).
 *
 * The summary runs after a turn, not in the request of a step: nobody reads it live. After a turn of the chat,
 * SummarizeConversationJob runs it on the AI queue. RunConversationScript runs it at once between two turns, so a
 * replay is repeatable. A turn that starts before the summary is ready runs with the first stage only, and the
 * context limit stays the guard.
 *
 * The history of a stored conversation starts at the first turn that the newest summary does not cover
 * (Conversation::$firstTurn), so the action counts the turns from that number.
 *
 * A summary that fails is not stored, and the conversation continues: a summary that is not valid, a summary with
 * an invented value in its wishes, its open questions, or its text, and an error of the AI provider. A note that
 * fails its check does not fail the summary: it is changed or dropped, and counted. The log line has the
 * conversation, the reason, and the counts, and no text of the conversation. The summary is a cost of Oktopus:
 * it uses no daily token budget.
 */
class SummarizeConversation
{
    use AsFake,
        AsObject;

    /**
     * True when the next turn starts above the threshold of a summary, and a turn before the kept turns has no
     * summary yet. The estimate of the next turn reserves the block of help articles (ADR 0034).
     */
    public static function isDue(?User $user, Channel $channel, Conversation $conversation): bool
    {
        if (self::lastTurn($conversation) - self::keepTurns() <= (ConversationSummary::latestFor($conversation->id)->through_turn ?? 0)) {
            return false;
        }

        return ContextLimit::estimateBeforeQuestion($user, $channel, '', $conversation) >= (float) config('support.conversations.summarize_at') * ContextLimit::tokens();
    }

    /**
     * The request for a new summary, with the stored summary or the reason of its refusal. Null when no turn before
     * the kept turns is without a summary.
     *
     * @throws AiProviderTimeoutException
     * @throws AiProviderUnavailableException
     */
    public function handle(Conversation $conversation, ?string $model = null): ?SummaryAttempt
    {
        $previous = ConversationSummary::latestFor($conversation->id);
        $turns = Turns::of($conversation->history);
        $from = max(($previous->through_turn ?? 0) + 1, $conversation->firstTurn);
        $through = self::lastTurn($conversation) - self::keepTurns();

        if ($through < $from) {
            return null;
        }

        $agent = new ConversationSummaryAgent;
        $model ??= (string) config('support.conversations.summary_model');
        $summarized = array_slice($turns, $from - $conversation->firstTurn, $through - $from + 1);
        $prompt = ConversationSummaryPrompt::for($previous, $summarized, $from);

        try {
            $response = $agent->prompt($prompt, model: $model);
        } catch (ProviderConnectionException $exception) {
            throw new AiProviderTimeoutException($exception);
        } catch (AiException|RequestException $exception) {
            throw new AiProviderUnavailableException($exception);
        }

        $context = [
            'conversation_id' => $conversation->id,
            'through_turn' => $through,
            'model' => $model,
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
        ];

        $validator = Validator::make($response->toArray(), $agent->validationRules());

        if ($validator->fails()) {
            Log::warning('The model wrote a conversation summary that is not valid. The conversation continues without it.', [...$context, 'fields' => array_keys($validator->failed())]);

            return new SummaryAttempt(null, $model, $response->usage->inputTokens, $response->usage->outputTokens, SummaryAttempt::NotValid, cacheReadTokens: $response->usage->cacheReadInputTokens, cacheWriteTokens: $response->usage->cacheWriteInputTokens);
        }

        /** @var array{notes: list<array{turn: int, source: string, tool: ?string, text: string}>, wishes: list<string>, open_questions: list<string>, text: string} $summary */
        $summary = $validator->validated();
        $invented = CheckConversationSummary::inventedValues($summary, $prompt);

        if ($invented !== []) {
            Log::warning('The model wrote a conversation summary with values that are not in the conversation. The conversation continues without it.', [...$context, 'invented_values' => count($invented)]);

            return new SummaryAttempt(null, $model, $response->usage->inputTokens, $response->usage->outputTokens, SummaryAttempt::InventedValues, cacheReadTokens: $response->usage->cacheReadInputTokens, cacheWriteTokens: $response->usage->cacheWriteInputTokens);
        }

        $notes = CheckConversationNotes::check($summary['notes'], $summarized, $from);
        $wishes = $previous->summary['wishes'] ?? [];

        $row = ConversationSummary::query()->create([
            'conversation_id' => $conversation->id,
            'through_turn' => $through,
            'summary' => [
                'notes' => [...($previous->summary['notes'] ?? []), ...array_map(fn (ConversationNote $note): array => $note->toArray(), $notes->notes)],
                'wishes' => [...$wishes, ...array_values(array_diff(array_unique($summary['wishes']), $wishes))],
                'open_questions' => $summary['open_questions'],
                'text' => $summary['text'],
            ],
            'model' => $model,
            'instructions_version' => $agent->instructionsVersion(),
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
        ]);

        Log::info('The model wrote a conversation summary.', [...$context, 'notes' => count($notes->notes), 'notes_changed' => $notes->changed, 'notes_dropped' => $notes->dropped]);

        return new SummaryAttempt($row, $model, $response->usage->inputTokens, $response->usage->outputTokens, notes: count($notes->notes), notesChanged: $notes->changed, notesDropped: $notes->droppedCount(), cacheReadTokens: $response->usage->cacheReadInputTokens, cacheWriteTokens: $response->usage->cacheWriteInputTokens);
    }

    /**
     * The number of the last turn in the history of the conversation.
     */
    private static function lastTurn(Conversation $conversation): int
    {
        return $conversation->firstTurn - 1 + count(Turns::of($conversation->history));
    }

    /**
     * The newest turns of the history that stay whole.
     */
    public static function keepTurns(): int
    {
        return (int) config('support.conversations.keep_turns');
    }
}
