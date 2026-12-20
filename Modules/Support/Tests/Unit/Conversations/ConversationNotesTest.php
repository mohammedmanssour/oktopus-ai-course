<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Modules\Support\Conversations\ConversationNote;
use Modules\Support\Conversations\ConversationNotes;
use Modules\Support\Enums\NoteSource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ConversationNotesTest extends TestCase
{
    private const string Stable = 'Read from Oktopus. These values do not change: you can state them.';

    private const string Pointers = 'Read from Oktopus. Each line is a tool call of an earlier turn, so it also shows what the user asked about in that turn. The values are not kept, because they can change or they are old: call the tool again if a question needs them.';

    private const string User = 'The user said. This is a statement that nobody checked: check it with a tool before you state it as a fact. If no tool can check it, say that you cannot check it.';

    private const string Assistant = 'The assistant said. This is what you told the user. It is not data of Oktopus.';

    #[Test]
    public function each_group_has_its_title_with_its_rule_and_a_note_of_data_that_can_change_keeps_only_its_pointer(): void
    {
        $this->assertSame([
            '',
            self::Stable,
            '- Turn 2, LookupTrip {"trip_id":150}: Trip 150 on 18 October had a final fare of 112.60.',
            '',
            self::Pointers,
            '- Turn 1: ListTrips {}',
            '',
            self::User,
            '- Turn 3: The user said that Oktopus refunded 96.69 for trip 111.',
            '',
            self::Assistant,
            '- Turn 6: The assistant said that the final fare of trip 10 was 12.43 above the estimate.',
        ], ConversationNotes::lines($this->notes(), 10));
    }

    #[Test]
    public function above_the_maximum_the_notes_of_the_assistant_go_first_and_then_the_oldest_tool_notes_become_pointers(): void
    {
        $notes = [
            ...$this->notes(),
            new ConversationNote(7, NoteSource::Tool, 'Trip 150 started at 14:38.', 'LookupTrip', ['trip_id' => 150]),
            new ConversationNote(8, NoteSource::Tool, 'Trip 151 had a final fare of 26.71.', 'LookupTrip', ['trip_id' => 151]),
        ];

        $this->assertSame([
            '',
            self::Stable,
            '- Turn 7, LookupTrip {"trip_id":150}: Trip 150 started at 14:38.',
            '- Turn 8, LookupTrip {"trip_id":151}: Trip 151 had a final fare of 26.71.',
            '',
            self::Pointers,
            '- Turn 1: ListTrips {}',
            '- Turn 2: LookupTrip {"trip_id":150}',
            '',
            self::User,
            '- Turn 3: The user said that Oktopus refunded 96.69 for trip 111.',
        ], ConversationNotes::lines($notes, 3));
    }

    #[Test]
    public function the_notes_of_the_user_go_last_because_no_tool_can_read_them_again(): void
    {
        $this->assertSame(['', self::Pointers, '- Turn 1: ListTrips {}', '- Turn 2: LookupTrip {"trip_id":150}', '', self::User, '- Turn 3: The user said that Oktopus refunded 96.69 for trip 111.'], ConversationNotes::lines($this->notes(), 1));
    }

    #[Test]
    public function the_pointers_to_one_tool_call_are_one_line_with_each_turn_one_time(): void
    {
        $notes = [
            new ConversationNote(2, NoteSource::Tool, 'Trip 150 had a final fare of 112.60.', 'LookupTrip', ['trip_id' => 150]),
            new ConversationNote(5, NoteSource::Tool, 'Trip 150 took 48 minutes.', 'LookupTrip', ['trip_id' => 150]),
            new ConversationNote(6, NoteSource::Tool, 'The rider has 8 cancelled trips.', 'ListTrips', ['status' => 'cancelled']),
            new ConversationNote(6, NoteSource::Tool, 'The newest cancelled trip is trip 266.', 'ListTrips', ['status' => 'cancelled']),
            new ConversationNote(9, NoteSource::Tool, 'Trip 151 had a final fare of 26.71.', 'LookupTrip', ['trip_id' => 151]),
        ];

        $this->assertSame(['- Turns 2, 5: LookupTrip {"trip_id":150}', '- Turn 6: ListTrips {"status":"cancelled"}'], array_slice(ConversationNotes::lines($notes, 1), 5, 2));
    }

    #[Test]
    public function no_notes_give_no_lines(): void
    {
        $this->assertSame([], ConversationNotes::lines([], 30));
    }

    /**
     * @return list<ConversationNote>
     */
    private function notes(): array
    {
        return [
            new ConversationNote(1, NoteSource::Tool, 'The rider paid 1,992.91 in total for 37 completed trips.', 'ListTrips', []),
            new ConversationNote(2, NoteSource::Tool, 'Trip 150 on 18 October had a final fare of 112.60.', 'LookupTrip', ['trip_id' => 150]),
            new ConversationNote(3, NoteSource::User, 'The user said that Oktopus refunded 96.69 for trip 111.'),
            new ConversationNote(6, NoteSource::Assistant, 'The assistant said that the final fare of trip 10 was 12.43 above the estimate.'),
        ];
    }
}
