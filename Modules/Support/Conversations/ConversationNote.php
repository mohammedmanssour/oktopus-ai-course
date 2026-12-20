<?php

namespace Modules\Support\Conversations;

use Modules\Support\Enums\NoteSource;

/**
 * One fact of a conversation, with its turn and its source (ADR 0024). A note from a tool keeps the tool call that
 * read it: the name of the tool and its arguments. That is the pointer: the model can read the data again with it.
 *
 * The notes of a conversation are a part of its summary row (ConversationSummary). Code checks each note before
 * Oktopus stores it (CheckConversationNotes), and ConversationNotes writes them into the block that the model reads.
 */
final readonly class ConversationNote
{
    /**
     * @param  int  $turn  the turn of the fact, from 1
     * @param  ?string  $tool  the name of the tool that read the fact; null for a note that is not from a tool
     * @param  ?array<string, mixed>  $arguments  the arguments of that tool call; null for a note that is not from a tool
     */
    public function __construct(
        public int $turn,
        public NoteSource $source,
        public string $text,
        public ?string $tool = null,
        public ?array $arguments = null,
    ) {}

    /**
     * @param  array{turn: int, source: string, text: string, tool?: ?string, arguments?: ?array<string, mixed>}  $note
     */
    public static function fromArray(array $note): self
    {
        return new self((int) $note['turn'], NoteSource::from($note['source']), (string) $note['text'], $note['tool'] ?? null, $note['arguments'] ?? null);
    }

    /**
     * @return array{turn: int, source: string, text: string, tool: ?string, arguments: ?array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['turn' => $this->turn, 'source' => $this->source->value, 'text' => $this->text, 'tool' => $this->tool, 'arguments' => $this->arguments];
    }

    /**
     * The tool call that read the fact, as the model writes one: `LookupTrip {"trip_id":150}`. Null for a note
     * that is not from a tool.
     */
    public function pointer(): ?string
    {
        if ($this->tool === null) {
            return null;
        }

        return $this->tool.' '.json_encode((object) ($this->arguments ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
