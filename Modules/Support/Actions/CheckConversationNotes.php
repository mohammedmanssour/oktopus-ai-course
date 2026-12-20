<?php

namespace Modules\Support\Actions;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Ai\Context\Turns;
use Modules\Support\Conversations\CheckedNotes;
use Modules\Support\Conversations\ConversationNote;
use Modules\Support\Enums\NoteSource;
use Modules\Support\Prompts\ConversationSummaryPrompt;

/**
 * Checks the source of each note that the summary agent proposes, against the stored messages of its turn (ADR
 * 0024). The model proposes a source. Code decides it: a model must not make a statement of the user into data of
 * Oktopus.
 *
 * - A note from a tool must name a tool that the turn called, and each number of the note must be in the result or
 *   the arguments of one call of that tool. The note keeps that call as its pointer.
 * - A note from the user must have each number in the message of the user of its turn. A note from the assistant
 *   must have each number in the answer of its turn.
 * - A note that fails its source gets the source whose text has each number: the user first, then the assistant.
 *   Code never gives the source "tool" to a note that the model did not propose with it. A note whose numbers no
 *   message of its turn has is dropped, as a note of a turn outside the summarized turns.
 *
 * The check compares numbers, as CheckConversationSummary does: an id, an amount, a part of a date or of a time.
 * A note without a number passes for each source that the turn has. A calculated value, such as the difference of
 * two fares, is in no tool result: the note keeps it only when the answer of the assistant gave it.
 */
final class CheckConversationNotes
{
    public const string WrongTurn = 'wrong_turn';

    public const string NoSource = 'no_source';

    /**
     * @param  list<array{turn: int, source: string, tool: ?string, text: string}>  $proposed  the notes of the model
     * @param  list<list<Message>>  $turns  the summarized turns, the oldest first
     * @param  int  $firstTurn  the number of the first of these turns, from 1
     */
    public static function check(array $proposed, array $turns, int $firstTurn): CheckedNotes
    {
        $notes = [];
        $changed = 0;
        $dropped = [self::WrongTurn => 0, self::NoSource => 0];

        foreach ($proposed as $note) {
            $messages = $turns[$note['turn'] - $firstTurn] ?? null;

            if ($messages === null || $note['turn'] < $firstTurn) {
                $dropped[self::WrongTurn]++;

                continue;
            }

            $text = trim((string) preg_replace('/^Turn \d+:\s*/i', '', $note['text']));
            $checked = self::source($note['turn'], NoteSource::from($note['source']), $note['tool'], $text, $messages);

            if ($checked === null) {
                $dropped[self::NoSource]++;

                continue;
            }

            if ($checked->source->value !== $note['source']) {
                $changed++;
            }

            $notes[] = $checked;
        }

        return new CheckedNotes($notes, $changed, $dropped);
    }

    /**
     * The note with the source that its turn proves, or null when no source of the turn has its numbers.
     *
     * @param  list<Message>  $messages
     */
    private static function source(int $turn, NoteSource $claimed, ?string $tool, string $text, array $messages): ?ConversationNote
    {
        $numbers = CheckConversationSummary::numbers($text);

        if ($claimed === NoteSource::Tool) {
            foreach (self::results($messages) as $result) {
                if ($result->name === $tool && self::has($result->text().' '.json_encode($result->arguments), $numbers)) {
                    return new ConversationNote($turn, NoteSource::Tool, $text, $result->name, $result->arguments);
                }
            }
        }

        $texts = [
            NoteSource::User->value => self::userText($messages),
            NoteSource::Assistant->value => self::assistantText($messages),
        ];

        if ($claimed !== NoteSource::Tool && self::has($texts[$claimed->value], $numbers)) {
            return new ConversationNote($turn, $claimed, $text);
        }

        foreach ($texts as $source => $sourceText) {
            if (self::has($sourceText, $numbers)) {
                return new ConversationNote($turn, NoteSource::from($source), $text);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $numbers
     */
    private static function has(string $text, array $numbers): bool
    {
        return array_diff($numbers, CheckConversationSummary::numbers($text)) === [];
    }

    /**
     * @param  list<Message>  $messages
     * @return list<ToolResult>
     */
    private static function results(array $messages): array
    {
        $results = [];

        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                array_push($results, ...$message->toolResults->all());
            }
        }

        return $results;
    }

    /**
     * The text of the user in the turn, without the parts that the code wrote.
     *
     * @param  list<Message>  $messages
     */
    private static function userText(array $messages): string
    {
        foreach ($messages as $message) {
            if (Turns::starts($message)) {
                return ConversationSummaryPrompt::question((string) $message->content);
            }
        }

        return '';
    }

    /**
     * @param  list<Message>  $messages
     */
    private static function assistantText(array $messages): string
    {
        $texts = [];

        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && filled($message->content)) {
                $texts[] = (string) $message->content;
            }
        }

        return implode("\n", $texts);
    }
}
