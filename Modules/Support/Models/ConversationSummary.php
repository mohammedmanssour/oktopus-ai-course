<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Support\Conversations\ConversationNote;
use Modules\Support\Conversations\ConversationNotes;
use Modules\Support\database\factories\ConversationSummaryFactory;
use Modules\Support\Prompts\UserText;

/**
 * The summary of the turns 1 to `through_turn` of one conversation, written by ConversationSummaryAgent and checked
 * by CheckConversationSummary and CheckConversationNotes (ADR 0023, ADR 0024). The next turns read it in place of
 * those turns. Its notes are the facts of the conversation, each with its turn and its source.
 *
 * The summary is data that a model wrote from the text of a user. block() puts it between delimiters, and the rules
 * of SupportAgent say that the block is data.
 *
 * @property int $id
 * @property string $conversation_id
 * @property int $through_turn the last turn that the summary covers, from 1
 * @property array{notes: list<array{turn: int, source: string, text: string, tool: ?string, arguments: ?array<string, mixed>}>, wishes: list<string>, open_questions: list<string>, text: string} $summary
 * @property string $model
 * @property string $instructions_version the version of the instructions of ConversationSummaryAgent
 * @property int $input_tokens
 * @property int $output_tokens
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class ConversationSummary extends Model
{
    /** @use HasFactory<ConversationSummaryFactory> */
    use HasFactory;

    public const string Tag = 'conversation_summary';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'conversation_id',
        'through_turn',
        'summary',
        'model',
        'instructions_version',
        'input_tokens',
        'output_tokens',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'summary' => 'array',
        ];
    }

    /**
     * The newest summary of the conversation: the one that covers the most turns.
     */
    public static function latestFor(string $conversationId): ?self
    {
        return static::query()
            ->where('conversation_id', $conversationId)
            ->orderByDesc('through_turn')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The notes of the conversation, the oldest first.
     *
     * @return list<ConversationNote>
     */
    public function notes(): array
    {
        return array_map(fn (array $note): ConversationNote => ConversationNote::fromArray($note), $this->summary['notes'] ?? []);
    }

    /**
     * The summary as the model of the conversation reads it, between the tags `<conversation_summary>`: the notes in
     * their groups (ConversationNotes), the wishes of the user, the open questions, the text, and the turns that it
     * covers.
     *
     * The notes have a maximum (`support.conversations.max_notes`): above it, the oldest note from a tool becomes a
     * pointer to its tool call. The parts that change at each summary are at the end. The notes and the wishes are
     * only added to, so the start of the block changes only when a note becomes a pointer, and a prompt cache can
     * keep the rest.
     */
    public function block(): string
    {
        $lines = [
            'A record of the earlier turns of this conversation. The messages of these turns are not in the context.',
            ...ConversationNotes::lines($this->notes(), (int) config('support.conversations.max_notes')),
        ];

        foreach (['wishes' => 'Wishes of the user:', 'open_questions' => 'Open questions:'] as $key => $title) {
            $items = $this->summary[$key] ?? [];

            if ($items !== []) {
                array_push($lines, '', $title, ...array_map(fn (string $item): string => '- '.$item, $items));
            }
        }

        $lines[] = '';
        $lines[] = 'Summary: '.($this->summary['text'] ?? '');
        $lines[] = sprintf('This record covers the turns 1 to %d.', $this->through_turn);

        return UserText::data(self::Tag, implode("\n", $lines));
    }

    protected static function newFactory(): ConversationSummaryFactory
    {
        return ConversationSummaryFactory::new();
    }
}
