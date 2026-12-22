<?php

namespace Modules\Support\Conversations;

use Illuminate\Support\Carbon;
use Laravel\Ai\Approvals\PendingApproval;
use Modules\Support\Prompts\QuestionPrompt;

/**
 * The messages of a stored conversation as the client shows them (ADR 0028). It is not the history: the history is
 * what the model reads, and the transcript is what the user reads. The two come from the same rows.
 *
 * Each message has the form of a UI message of `useChat` of the Vercel AI SDK, so the page shows a loaded turn as
 * it showed the live stream:
 *
 * - A user row gives the text of the user: the question between the tags `<support_request>` of the stored prompt
 *   (QuestionPrompt::questionOf()). The task line and `<request_context>` stay in the history.
 * - An assistant row gives the parts of each step in the sequence of the stream: `step-start`, the reasoning, the
 *   text, and one part for each tool call with its input and its output. The SDK has Vercel::toUiMessages(), but it
 *   puts the text of the turn before each tool call and has no step parts: a loaded turn then looks different.
 * - A tool call with no result is a call of a failed turn: the part has the state `output-error`. A call that waits
 *   for an approval has the state `approval-requested` with its reason (Module 19).
 *
 * Each message has `metadata`: the time, and for an answer, the status of the turn: `completed`, `failed`, or `paused`.
 *
 * @phpstan-type StoredRow object{id: string, role: string, content: string, steps: string, status: string, created_at: string}
 */
final class Transcript
{
    public const string Interrupted = 'The run ended before this tool call returned a result.';

    /**
     * @param  iterable<StoredRow>  $rows  the stored rows of the conversation, the oldest first
     * @return list<array{id: string, role: string, parts: list<array<string, mixed>>, metadata: array<string, string>}>
     */
    public static function messages(iterable $rows): array
    {
        $messages = [];

        foreach ($rows as $row) {
            $createdAt = Carbon::parse($row->created_at)->toIso8601String();

            $messages[] = $row->role === 'user'
                ? [
                    'id' => $row->id,
                    'role' => 'user',
                    'parts' => [['type' => 'text', 'text' => QuestionPrompt::questionOf((string) $row->content)]],
                    'metadata' => ['createdAt' => $createdAt],
                ]
                : [
                    'id' => $row->id,
                    'role' => 'assistant',
                    'parts' => self::partsOf(json_decode((string) $row->steps, true) ?: []),
                    'metadata' => ['createdAt' => $createdAt, 'status' => (string) $row->status],
                ];
        }

        return $messages;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private static function partsOf(array $steps): array
    {
        $parts = [];

        foreach ($steps as $step) {
            $parts[] = ['type' => 'step-start'];

            if (filled($step['reasoning'] ?? null)) {
                $parts[] = ['type' => 'reasoning', 'text' => $step['reasoning'], 'state' => 'done'];
            }

            if (filled($step['content'] ?? null)) {
                $parts[] = ['type' => 'text', 'text' => $step['content'], 'state' => 'done'];
            }

            foreach ($step['tool_calls'] ?? [] as $call) {
                $parts[] = self::toolPart($call);
            }
        }

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private static function toolPart(array $call): array
    {
        $part = fn (string $state, array $more = []): array => [
            'type' => 'tool-'.$call['name'],
            'toolCallId' => $call['id'],
            'state' => $state,
            'input' => $call['arguments'] ?? [],
            ...$more,
        ];

        return match (true) {
            PendingApproval::isPending($call) => $part('approval-requested', ['approval' => ['id' => $call['id'], 'reason' => $call['approval_reason'] ?? null]]),
            ($call['denied'] ?? false) === true => $part('output-denied'),
            ! array_key_exists('result', $call) => $part('output-error', ['errorText' => self::Interrupted]),
            ($call['failed'] ?? false) === true => $part('output-error', ['errorText' => 'The tool call failed.']),
            default => $part('output-available', ['output' => $call['result']]),
        };
    }
}
