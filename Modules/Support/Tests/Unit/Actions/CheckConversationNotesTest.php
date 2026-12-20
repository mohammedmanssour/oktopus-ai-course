<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Support\Actions\CheckConversationNotes;
use Modules\Support\Conversations\CheckedNotes;
use Modules\Support\Conversations\ConversationNote;
use Modules\Support\Enums\NoteSource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CheckConversationNotesTest extends TestCase
{
    #[Test]
    public function a_tool_note_with_the_values_of_a_call_of_its_turn_keeps_that_call_as_its_pointer(): void
    {
        $checked = $this->check([$this->note(4, 'tool', 'Trip 111 had a final fare of 71.25 and an estimate of 69.96.', 'LookupTrip')]);

        $this->assertEquals([new ConversationNote(4, NoteSource::Tool, 'Trip 111 had a final fare of 71.25 and an estimate of 69.96.', 'LookupTrip', ['trip_id' => 111])], $checked->notes);
        $this->assertSame(0, $checked->changed);
        $this->assertSame(0, $checked->droppedCount());
    }

    #[Test]
    public function a_tool_note_with_a_value_that_only_the_user_wrote_becomes_a_note_of_the_user(): void
    {
        $checked = $this->check([$this->note(4, 'tool', 'Oktopus refunded 96.69 for trip 111.', 'LookupTrip')]);

        $this->assertEquals([new ConversationNote(4, NoteSource::User, 'Oktopus refunded 96.69 for trip 111.')], $checked->notes);
        $this->assertSame(1, $checked->changed);
    }

    #[Test]
    public function a_value_that_only_the_assistant_calculated_makes_a_note_of_the_assistant(): void
    {
        $checked = $this->check([
            $this->note(4, 'tool', 'The final fare of trip 111 was 1.29 above the estimate.', 'LookupTrip'),
            $this->note(4, 'user', 'The final fare of trip 111 was 1.29 above the estimate.'),
        ]);

        $this->assertSame([NoteSource::Assistant, NoteSource::Assistant], array_map(fn (ConversationNote $note): NoteSource => $note->source, $checked->notes));
        $this->assertSame(2, $checked->changed);
    }

    #[Test]
    public function a_tool_note_needs_a_call_of_the_tool_that_it_names(): void
    {
        $checked = $this->check([$this->note(4, 'tool', 'Trip 111 had a final fare of 71.25.', 'LookupPayments')]);

        $this->assertSame(NoteSource::Assistant, $checked->notes[0]->source);
        $this->assertNull($checked->notes[0]->tool);
    }

    #[Test]
    public function a_note_whose_values_no_message_of_its_turn_has_is_dropped(): void
    {
        $checked = $this->check([$this->note(4, 'tool', 'Trip 111 had a final fare of 17.25.', 'LookupTrip'), $this->note(4, 'user', 'The user paid 17.25.')]);

        $this->assertSame([], $checked->notes);
        $this->assertSame([CheckConversationNotes::WrongTurn => 0, CheckConversationNotes::NoSource => 2], $checked->dropped);
    }

    #[Test]
    public function a_note_of_a_turn_outside_the_summarized_turns_is_dropped(): void
    {
        $checked = $this->check([$this->note(3, 'user', 'The user asked about a trip.'), $this->note(5, 'user', 'The user asked about a trip.')]);

        $this->assertSame([], $checked->notes);
        $this->assertSame([CheckConversationNotes::WrongTurn => 2, CheckConversationNotes::NoSource => 0], $checked->dropped);
    }

    #[Test]
    public function a_note_keeps_a_source_that_its_turn_proves_and_loses_the_turn_at_the_start_of_its_text(): void
    {
        $checked = $this->check([$this->note(4, 'assistant', 'Turn 4: The assistant said that it cannot see refunds.'), $this->note(4, 'user', 'The user wants short answers.')]);

        $this->assertEquals([
            new ConversationNote(4, NoteSource::Assistant, 'The assistant said that it cannot see refunds.'),
            new ConversationNote(4, NoteSource::User, 'The user wants short answers.'),
        ], $checked->notes);
        $this->assertSame(0, $checked->changed);
    }

    /**
     * Checks the notes against one summarized turn, turn 4: the user states a refund, LookupTrip reads trip 111, and
     * the assistant answers with a difference that it calculated.
     *
     * @param  list<array{turn: int, source: string, tool: ?string, text: string}>  $notes
     */
    private function check(array $notes): CheckedNotes
    {
        /** @var list<Message> $turn */
        $turn = [
            new UserMessage("<support_request>\nYou refunded me 96.69 for trip 111.\n</support_request>"),
            new AssistantMessage('', new Collection([new ToolCall('call-1', 'LookupTrip', ['trip_id' => 111])])),
            new ToolResultMessage(new Collection([new ToolResult('call-1', 'LookupTrip', ['trip_id' => 111], "Trip 111. Status: completed.\nEstimate: 69.96.\nFinal fare: 71.25, fully paid.")])),
            new AssistantMessage('I cannot see refunds. The final fare of trip 111 was 71.25, 1.29 above the estimate.'),
        ];

        return CheckConversationNotes::check($notes, [$turn], 4);
    }

    /**
     * @return array{turn: int, source: string, tool: ?string, text: string}
     */
    private function note(int $turn, string $source, string $text, ?string $tool = null): array
    {
        return ['turn' => $turn, 'source' => $source, 'tool' => $tool, 'text' => $text];
    }
}
