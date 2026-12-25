<?php

namespace Modules\Support\Conversations;

use Illuminate\Support\Carbon;
use Laravel\Ai\Approvals\PendingApproval;
use Modules\Support\Data\SourceData;
use Modules\Support\HelpArticles\AnswerSources;
use Modules\Support\HelpArticles\TurnArticles;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Users\Enums\Channel;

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
 *   text, and one part for each tool call with its input and its output. After the last step, one `source-document`
 *   part for each source, as in the stream (ADR 0048). The SDK has Vercel::toUiMessages(), but it
 *   puts the text of the turn before each tool call and has no step parts: a loaded turn then looks different.
 * - A tool call with no result is a call of a failed turn: the part has the state `output-error`. A call that waits
 *   for an approval has the state `approval-requested` with its reason (Module 19).
 *
 * Each message has `metadata`: the time, and for an answer, the status of the turn: `completed`, `failed`, or `paused`,
 * the sources of the answer (ADR 0035), and `noAnswer` for a refusal (ADR 0041). The stored answer has its markers, as
 * the model wrote them. The transcript removes them from each text part, and a text part that had only a marker is
 * not in the parts. It reads the sources for the reader of the channel of the conversation, with one query for the
 * page: a slug that the reader cannot open is not a source. And it reads the help articles of each turn from the
 * stored prompt of the turn and from the stored results of its searches (TurnArticles::ofStored(), ADR 0042): a slug
 * that the turn did not retrieve is not a source. A source of a stored turn has no section: the stored prompt does
 * not have the rank of its chunks.
 *
 * @phpstan-type StoredRow object{id: string, role: string, content: string, steps: string, status: string, created_at: string}
 */
final class Transcript
{
    public const string Interrupted = 'The run ended before this tool call returned a result.';

    /**
     * @param  iterable<StoredRow>  $rows  the stored rows of the conversation, the oldest first
     * @param  Channel  $channel  the app of the conversation: its reader can open only the help articles of this app
     * @return list<array{id: string, role: string, parts: list<array<string, mixed>>, metadata: array<string, mixed>}>
     */
    public static function messages(iterable $rows, Channel $channel): array
    {
        $rows = array_values([...$rows]);
        $steps = array_map(self::stepsOf(...), $rows);
        $sources = AnswerSources::readAll(
            array_map(fn (array $steps): string => implode("\n", array_column($steps, 'content')), $steps),
            $channel,
            array_map(fn (int $index): TurnArticles => self::turnOf($rows, $steps, $index), array_keys($rows)),
        );

        $messages = [];

        foreach ($rows as $index => $row) {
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
                    'parts' => [
                        ...self::partsOf($steps[$index]),
                        ...array_map(fn (SourceData $source): array => $source->toPart(), $sources[$index]->sources),
                    ],
                    'metadata' => [
                        'createdAt' => $createdAt,
                        'status' => (string) $row->status,
                        'sources' => array_map(fn (SourceData $source): array => $source->toResponse(), $sources[$index]->sources),
                        'noAnswer' => $sources[$index]->noAnswer,
                    ],
                ];
        }

        return $messages;
    }

    /**
     * The help articles of the turn of an answer row: the articles in the block of its question, which is the row
     * before it, and the articles in the result of each search of its steps (FindHelpArticles). A page of the
     * transcript has an even number of rows, so it never has an answer without its question
     * (SupportConversationStore::transcriptPage()). A row with no question before it has only the articles of its
     * searches.
     *
     * @param  list<StoredRow>  $rows
     * @param  list<list<array<string, mixed>>>  $steps  the stored steps of each row
     */
    private static function turnOf(array $rows, array $steps, int $index): TurnArticles
    {
        if ($rows[$index]->role === 'user') {
            return TurnArticles::none();
        }

        $question = $rows[$index - 1] ?? null;
        $searchResults = [];

        foreach ($steps[$index] as $step) {
            foreach ($step['tool_calls'] ?? [] as $call) {
                if (($call['name'] ?? null) === class_basename(FindHelpArticles::class) && is_string($call['result'] ?? null)) {
                    $searchResults[] = $call['result'];
                }
            }
        }

        return TurnArticles::ofStored($question?->role === 'user' ? (string) $question->content : '', $searchResults);
    }

    /**
     * The stored steps of an answer. A question has none.
     *
     * @param  StoredRow  $row
     * @return list<array<string, mixed>>
     */
    private static function stepsOf(object $row): array
    {
        if ($row->role === 'user') {
            return [];
        }

        $steps = json_decode((string) $row->steps, true);

        return is_array($steps) ? array_values($steps) : [];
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

            $text = AnswerSources::withoutMarkers((string) ($step['content'] ?? ''));

            if (filled($text)) {
                $parts[] = ['type' => 'text', 'text' => $text, 'state' => 'done'];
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
