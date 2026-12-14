<?php

namespace Modules\Support\Tests\Unit\Data;

use Laravel\Ai\Responses\Data\FinishReason;
use Modules\Support\Data\AgentResponseMetaData;
use Modules\Support\Data\TriageData;
use Modules\Support\Enums\AmountLabel;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Exceptions\TriageNotValidException;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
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

    #[Test]
    public function a_valid_answer_becomes_a_triage_with_its_usage(): void
    {
        $triage = TriageData::fromAgentResponse($this->structuredResponse($this->triageAnswer()));

        $this->assertSame(SupportRequestCategory::Fare, $triage->category);
        $this->assertCount(2, $triage->amounts);
        $this->assertSame('claude-sonnet-5-5', $triage->meta->model);
        $this->assertSame(2335, $triage->meta->input_tokens);
        $this->assertSame(146, $triage->meta->output_tokens);
    }

    #[Test]
    public function an_answer_that_reached_the_output_limit_is_cut_and_keeps_its_usage(): void
    {
        $exception = $this->failure(fn () => TriageData::fromAgentResponse(
            $this->structuredResponse([], FinishReason::Length, outputTokens: 50),
        ));

        $this->assertSame(TriageFailureReason::Cut, $exception->reason);
        $this->assertSame([], $exception->fields);
        $this->assertSame(50, $exception->meta->output_tokens);
        $this->assertFalse($exception->meta->is_complete);
    }

    #[Test]
    public function an_answer_that_the_ai_provider_refused_is_refused_also_when_it_is_complete(): void
    {
        $exception = $this->failure(fn () => TriageData::fromAgentResponse(
            $this->structuredResponse([], FinishReason::ContentFilter),
        ));

        $this->assertSame(TriageFailureReason::Refused, $exception->reason);
        $this->assertTrue($exception->meta->is_complete);
    }

    #[Test]
    public function an_empty_answer_that_stopped_normally_names_each_missing_field(): void
    {
        $exception = $this->failure(fn () => TriageData::fromAgentResponse($this->structuredResponse([])));

        $this->assertSame(TriageFailureReason::NotValid, $exception->reason);
        $this->assertSame(['category', 'priority', 'language', 'summary', 'is_safety_report', 'amounts'], $exception->fields);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $fields
     */
    #[Test]
    #[DataProvider('answersOutsideTheRules')]
    public function an_answer_outside_the_rules_of_the_schema_names_the_fields_that_failed(array $answer, array $fields): void
    {
        $exception = $this->failure(fn () => TriageData::fromAnswer($this->triageAnswer($answer), $this->meta()));

        $this->assertSame(TriageFailureReason::NotValid, $exception->reason);
        $this->assertSame($fields, $exception->fields);
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function answersOutsideTheRules(): array
    {
        return [
            'a summary above 200 characters' => [['summary' => str_repeat('a', 201)], ['summary']],
            'an empty summary' => [['summary' => ''], ['summary']],
            'a language that is a name' => [['language' => 'English'], ['language']],
            'a language in capital letters' => [['language' => 'EN'], ['language']],
            'a category that is not a case' => [['category' => 'fares'], ['category']],
            'a priority that is not a case' => [['priority' => 'critical'], ['priority']],
            'a safety flag that is a word' => [['is_safety_report' => 'yes'], ['is_safety_report']],
            'no amounts key' => [['amounts' => null], ['amounts']],
            'amounts that are not a list' => [['amounts' => ['first' => ['value' => 9040, 'currency' => 'AED', 'label' => 'estimate']]], ['amounts']],
            'an amount of zero' => [['amounts' => [['value' => 0, 'currency' => 'AED', 'label' => 'estimate']]], ['amounts.0.value']],
            'an amount with a decimal point' => [['amounts' => [['value' => 90.4, 'currency' => 'AED', 'label' => 'estimate']]], ['amounts.0.value']],
            'a currency in small letters' => [['amounts' => [['value' => 9040, 'currency' => 'aed', 'label' => 'estimate']]], ['amounts.0.currency']],
            'a currency that is a word' => [['amounts' => [['value' => 9040, 'currency' => 'dirhams', 'label' => 'estimate']]], ['amounts.0.currency']],
            'an amount without a currency key' => [['amounts' => [['value' => 9040, 'label' => 'estimate']]], ['amounts.0']],
            'a label that is not a case' => [['amounts' => [['value' => 9040, 'currency' => 'AED', 'label' => 'tip']]], ['amounts.0.label']],
            'two fields' => [['summary' => str_repeat('a', 201), 'language' => 'arabic'], ['language', 'summary']],
        ];
    }

    #[Test]
    #[TestWith(['summary of 200 characters'])]
    #[TestWith(['summary of 200 Arabic characters'])]
    public function a_summary_of_200_characters_passes_in_each_language(string $case): void
    {
        $summary = $case === 'summary of 200 characters' ? str_repeat('a', 200) : str_repeat('ب', 200);

        $this->assertSame($summary, TriageData::fromAnswer($this->triageAnswer(['summary' => $summary]), $this->meta())->summary);
    }

    #[Test]
    public function an_answer_without_an_amount_passes(): void
    {
        $this->assertSame([], TriageData::fromAnswer($this->triageAnswer(['amounts' => []]), $this->meta())->amounts);
    }

    #[Test]
    public function the_exception_names_the_fields_and_never_a_value(): void
    {
        $summary = str_repeat('My card 4111 1111 1111 1111 was charged. ', 6);

        $exception = $this->failure(fn () => TriageData::fromAnswer($this->triageAnswer(['summary' => $summary]), $this->meta()));

        $this->assertSame('The triage is not valid: not_valid (summary).', $exception->getMessage());
    }

    #[Test]
    #[TestWith(['I paid 90.40 AED and the final fare was 100.90.'])]
    #[TestWith(['estimate 90.4 then 100.9 dirhams'])]
    #[TestWith(['التقدير كان ٩٠٫٤٠ درهم ودفعت ١٠٠٫٩٠'])]
    #[TestWith(['Salam, estimate was 90.40 AED بس دفعت 100.90. why?'])]
    public function each_amount_that_is_in_the_text_passes(string $text): void
    {
        TriageData::fromArray($this->triageAnswer())->checkAmountsAgainst($text);

        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith(['I paid 113 AED for this.', 11300])]
    #[TestWith(['The fare was 1,250.50 AED.', 125050])]
    #[TestWith(['more than 5 dirhams extra', 500])]
    public function a_whole_number_and_a_number_with_a_thousands_separator_count_in_minor_units(string $text, int $value): void
    {
        TriageData::fromArray($this->triageAnswer(['amounts' => [['value' => $value, 'currency' => 'AED', 'label' => 'other']]]))
            ->checkAmountsAgainst($text);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function an_amount_that_is_not_in_the_text_is_invented(): void
    {
        $triage = TriageData::fromArray([...$this->triageAnswer(), 'meta' => $this->meta()->toArray()]);

        $exception = $this->failure(fn () => $triage->checkAmountsAgainst('The app said 90.40 AED when I booked. Why is the final fare higher?'));

        $this->assertSame(TriageFailureReason::InventedAmount, $exception->reason);
        $this->assertSame(['amounts.1.value'], $exception->fields);
        $this->assertSame(146, $exception->meta->output_tokens);
    }

    #[Test]
    public function an_amount_that_the_model_calculated_is_invented(): void
    {
        $triage = TriageData::fromArray([
            ...$this->triageAnswer(['amounts' => [['value' => 522, 'currency' => 'AED', 'label' => 'other']]]),
            'meta' => $this->meta()->toArray(),
        ]);

        $exception = $this->failure(fn () => $triage->checkAmountsAgainst('estimate was 23.65 and final fare 28.87, thats more than 5 dirhams extra'));

        $this->assertSame(['amounts.0.value'], $exception->fields);
    }

    private function meta(): AgentResponseMetaData
    {
        return AgentResponseMetaData::fromArray(['model' => 'claude-sonnet-5-5', 'input_tokens' => 2335, 'output_tokens' => 146, 'is_complete' => true]);
    }

    private function failure(callable $callback): TriageNotValidException
    {
        try {
            $callback();
        } catch (TriageNotValidException $exception) {
            return $exception;
        }

        $this->fail('The boundary accepted the answer.');
    }
}
