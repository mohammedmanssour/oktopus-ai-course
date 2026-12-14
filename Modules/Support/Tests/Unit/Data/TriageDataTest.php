<?php

namespace Modules\Support\Tests\Unit\Data;

use Modules\Support\Data\TriageData;
use Modules\Support\Enums\AmountLabel;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ValueError;

class TriageDataTest extends TestCase
{
    use MakesTriages;

    #[Test]
    public function it_changes_the_strings_of_the_model_into_enums(): void
    {
        $triage = TriageData::fromArray($this->triageAnswer(['category' => 'driver_application', 'priority' => 'high']));

        $this->assertSame(SupportRequestCategory::DriverApplication, $triage->category);
        $this->assertSame(SupportRequestPriority::High, $triage->priority);
        $this->assertSame('en', $triage->language);
        $this->assertFalse($triage->is_safety_report);
    }

    #[Test]
    public function it_changes_each_amount_into_a_data_object(): void
    {
        $triage = TriageData::fromArray($this->triageAnswer());

        $this->assertCount(2, $triage->amounts);
        $this->assertSame(9040, $triage->amounts[0]->value);
        $this->assertSame('AED', $triage->amounts[0]->currency);
        $this->assertSame(AmountLabel::Estimate, $triage->amounts[0]->label);
        $this->assertNull($triage->amounts[1]->currency);
    }

    #[Test]
    public function a_support_request_without_an_amount_has_an_empty_list(): void
    {
        $this->assertSame([], TriageData::fromArray($this->triageAnswer(['amounts' => []]))->amounts);
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[Test]
    #[DataProvider('valuesThatAreNotACase')]
    public function a_value_that_is_not_a_case_of_its_enum_stops_the_boundary(array $answer): void
    {
        $this->expectException(ValueError::class);

        TriageData::fromArray($this->triageAnswer($answer));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function valuesThatAreNotACase(): array
    {
        return [
            'category' => [['category' => 'fares']],
            'priority' => [['priority' => 'critical']],
            'label of an amount' => [['amounts' => [['value' => 9040, 'currency' => 'AED', 'label' => 'tip']]]],
        ];
    }

    #[Test]
    #[DataProvider('safetyReports')]
    public function it_is_a_safety_report_when_the_model_set_the_flag_or_gave_the_category(string $category, bool $flag, bool $expected): void
    {
        $triage = TriageData::fromArray($this->triageAnswer(['category' => $category, 'is_safety_report' => $flag]));

        $this->assertSame($expected, $triage->isSafetyReport());
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function safetyReports(): array
    {
        return [
            'the flag and the category' => ['safety', true, true],
            'the flag only' => ['refund', true, true],
            'the category only' => ['safety', false, true],
            'neither' => ['refund', false, false],
        ];
    }
}
