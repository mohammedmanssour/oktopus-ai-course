<?php

namespace Modules\Support\Conversations;

use Modules\Support\Enums\NoteSource;

/**
 * Writes the notes of a conversation as the lines of its summary block, in groups by source (ADR 0024). Each group
 * has a title with its rule, and rule 8 of SupportAgent tells the model to obey the titles:
 *
 * 1. Data of Oktopus that does not change (StableFacts), with its pointer: the model can state it.
 * 2. Pointers without values: the tool calls of data that can change, and of old notes. The model calls the tool
 *    again when a question needs the data. An old copy of a list or of a payment is a wrong answer.
 * 3. What the user said: a statement, not a fact. The model checks it with a tool, or says that it cannot.
 * 4. What the assistant said: text of a model, not data of Oktopus.
 *
 * The notes with text have a maximum (`support.conversations.max_notes`). Above it, the oldest notes go first, in
 * this sequence: the notes of the assistant, because they are the text of a model; then the notes from a tool,
 * which become pointers, because the tool can read their data again; then the notes of the user, because no tool
 * can read what the user said. Two pointers to the same tool call are one line with each turn. So the block grows
 * by one short line for each new tool call, and not by each value that a turn read.
 */
final class ConversationNotes
{
    /**
     * The sequence in which notes leave the block above the maximum.
     *
     * @var list<NoteSource>
     */
    private const array Eviction = [NoteSource::Assistant, NoteSource::Tool, NoteSource::User];

    /**
     * @param  list<ConversationNote>  $notes  the notes, the oldest first
     * @return list<string> the lines of the groups, each group after an empty line; empty without notes
     */
    public static function lines(array $notes, int $maxNotes): array
    {
        $kept = [];
        $pointers = [];

        foreach ($notes as $note) {
            if ($note->source === NoteSource::Tool && ! StableFacts::isStable($note)) {
                $pointers[(string) $note->pointer()][] = $note->turn;
            } else {
                $kept[] = $note;
            }
        }

        foreach (self::Eviction as $source) {
            foreach ($kept as $index => $note) {
                if (count($kept) <= $maxNotes) {
                    break 2;
                }

                if ($note->source === $source) {
                    if ($source === NoteSource::Tool) {
                        $pointers[(string) $note->pointer()][] = $note->turn;
                    }

                    unset($kept[$index]);
                }
            }
        }

        $kept = array_values($kept);
        uksort($pointers, fn (string $a, string $b): int => min($pointers[$a]) <=> min($pointers[$b]));

        $groups = [
            'Read from Oktopus. These values do not change: you can state them.' => array_map(
                fn (ConversationNote $note): string => sprintf('- Turn %d, %s: %s', $note->turn, $note->pointer(), $note->text),
                self::from($kept, NoteSource::Tool),
            ),
            'Read from Oktopus. Each line is a tool call of an earlier turn, so it also shows what the user asked about in that turn. The values are not kept, because they can change or they are old: call the tool again if a question needs them.' => array_map(
                fn (string $pointer, array $turns): string => sprintf('- %s: %s', self::turns($turns), $pointer),
                array_keys($pointers),
                array_values($pointers),
            ),
            'The user said. This is a statement that nobody checked: check it with a tool before you state it as a fact. If no tool can check it, say that you cannot check it.' => array_map(
                fn (ConversationNote $note): string => sprintf('- Turn %d: %s', $note->turn, $note->text),
                self::from($kept, NoteSource::User),
            ),
            'The assistant said. This is what you told the user. It is not data of Oktopus.' => array_map(
                fn (ConversationNote $note): string => sprintf('- Turn %d: %s', $note->turn, $note->text),
                self::from($kept, NoteSource::Assistant),
            ),
        ];

        $lines = [];

        foreach ($groups as $title => $items) {
            if ($items !== []) {
                array_push($lines, '', $title, ...$items);
            }
        }

        return $lines;
    }

    /**
     * @param  list<ConversationNote>  $notes
     * @return list<ConversationNote>
     */
    private static function from(array $notes, NoteSource $source): array
    {
        return array_values(array_filter($notes, fn (ConversationNote $note): bool => $note->source === $source));
    }

    /**
     * "Turn 2", or "Turns 2, 20" for a tool call that more than one turn made.
     *
     * @param  list<int>  $turns
     */
    private static function turns(array $turns): string
    {
        $turns = array_values(array_unique($turns));
        sort($turns);

        return (count($turns) === 1 ? 'Turn ' : 'Turns ').implode(', ', $turns);
    }
}
