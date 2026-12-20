<?php

namespace Modules\Support\Tests\Unit\Actions;

use Modules\Support\Actions\CheckConversationSummary;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CheckConversationSummaryTest extends TestCase
{
    private const string Source = "Turn 2\nUser: What was the final fare of my trip on 18 October?\nTool result of LookupTrip:\nTrip 150, requested 2026-10-18 14:38. Estimate 107.64 AED. Final fare 112.60 AED.\nAssistant: The final fare was 112.60 AED. You paid 1,992.91 AED in total.";

    #[Test]
    public function a_summary_with_the_values_of_the_turns_passes(): void
    {
        $summary = $this->summary(['Turn 2: trip 150 on 18 October at 14:38 had a final fare of 112.60 AED and an estimate of 107.64 AED.']);

        $this->assertSame([], CheckConversationSummary::inventedValues($summary, self::Source));
    }

    #[Test]
    public function an_invented_amount_fails_and_is_named(): void
    {
        $summary = $this->summary(['Turn 2: trip 150 had a final fare of 121.60 AED.']);

        $this->assertSame(['121.6'], CheckConversationSummary::inventedValues($summary, self::Source));
    }

    #[Test]
    public function a_calculated_value_fails(): void
    {
        $summary = $this->summary(['Turn 2: the final fare of trip 150 was 4.96 AED above the estimate.']);

        $this->assertSame(['4.96'], CheckConversationSummary::inventedValues($summary, self::Source));
    }

    #[Test]
    public function an_amount_or_a_date_in_a_different_form_passes(): void
    {
        $summary = $this->summary(['Turn 2: the rider paid 1992.91 AED in total.', 'Turn 2: trip 150, 18/10/2026, final fare 112.6.']);

        $this->assertSame([], CheckConversationSummary::inventedValues($summary, self::Source));
    }

    #[Test]
    public function each_part_of_the_summary_is_checked(): void
    {
        $summary = ['wishes' => ['Amounts without the word AED from turn 7.'], 'open_questions' => ['The fare of trip 999.'], 'text' => 'The rider asked about 3 trips.'];

        $this->assertSame(['7', '999', '3'], CheckConversationSummary::inventedValues($summary, self::Source));
    }

    #[Test]
    public function the_numbers_of_a_text_have_one_form(): void
    {
        $this->assertSame(['1992.91', '112.6', '0.5', '0', '2026', '10', '18', '14', '38'], CheckConversationSummary::numbers('1,992.91 and 112.60, 0.50 and 0, at 2026-10-18 14:38'));
    }

    /**
     * A summary with these sentences in its text. The notes have their own check (CheckConversationNotes).
     *
     * @param  list<string>  $sentences
     * @return array{wishes: list<string>, open_questions: list<string>, text: string}
     */
    private function summary(array $sentences): array
    {
        return ['wishes' => [], 'open_questions' => [], 'text' => implode(' ', $sentences)];
    }
}
