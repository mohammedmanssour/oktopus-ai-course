<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Support\Conversations\ConversationNote;
use Modules\Support\Conversations\StableFacts;
use Modules\Support\Enums\NoteSource;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class StableFactsTest extends TestCase
{
    /**
     * A new tool reads data that a conversation note can copy. A developer must decide if that data changes.
     */
    #[Test]
    public function each_tool_of_the_support_module_has_its_line_and_each_line_names_a_tool(): void
    {
        $names = [];

        foreach (glob(module_path('Support', 'Tools/*.php')) ?: [] as $file) {
            $class = 'Modules\\Support\\Tools\\'.basename($file, '.php');

            if (is_subclass_of($class, Tool::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $names[] = ToolNameResolver::resolve((new ReflectionClass($class))->newInstanceWithoutConstructor());
            }
        }

        sort($names);
        $lines = array_keys(StableFacts::Tools);
        sort($lines);

        $this->assertNotSame([], $names);
        $this->assertSame($names, $lines);
    }

    #[Test]
    public function a_note_of_a_trip_that_ended_is_stable_until_it_names_a_paid_state_or_a_status(): void
    {
        $this->assertTrue(StableFacts::isStable($this->note('LookupTrip', 'Trip 150 on 18 October had a final fare of 112.60.')));
        $this->assertTrue(StableFacts::isStable($this->note('LookupTrip', 'Trip 91 was cancelled because no driver accepted it.')));
        $this->assertFalse(StableFacts::isStable($this->note('LookupTrip', 'Trip 150 had a final fare of 112.60, fully paid.')));
        $this->assertFalse(StableFacts::isStable($this->note('LookupTrip', 'Trip 300 is en route.')));
    }

    #[Test]
    public function a_note_of_a_list_of_payments_or_of_a_status_is_never_stable(): void
    {
        $this->assertFalse(StableFacts::isStable($this->note('ListTrips', 'The rider has 37 completed trips.')));
        $this->assertFalse(StableFacts::isStable($this->note('LookupPayments', 'Trip 150 had two payments.')));
        $this->assertFalse(StableFacts::isStable($this->note('LookupDriverStatus', 'The driver was online at 10:00.')));
        $this->assertFalse(StableFacts::isStable($this->note('UnknownTool', 'Trip 150.')));
    }

    #[Test]
    public function a_note_that_is_not_from_a_tool_is_never_stable(): void
    {
        $this->assertFalse(StableFacts::isStable(new ConversationNote(3, NoteSource::User, 'Trip 150 had a final fare of 110.20.')));
        $this->assertFalse(StableFacts::isStable(new ConversationNote(3, NoteSource::Assistant, 'Trip 150 had a final fare of 112.60.')));
    }

    private function note(string $tool, string $text): ConversationNote
    {
        return new ConversationNote(2, NoteSource::Tool, $text, $tool, ['trip_id' => 150]);
    }
}
