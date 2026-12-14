<?php

namespace Modules\Support\Data;

use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Exceptions\TriageNotValidException;
use MohammedManssour\DTO\Support\MapInto;

/**
 * The triage of one support request, as the model wrote it.
 *
 * fromAgentResponse() is the boundary between the model and the app: the only place that reads the array of
 * the model. It refuses an answer that is cut or refused, and an answer that does not pass the rules of the
 * output schema. Then it changes each string of an enum field into its case. Code behind the boundary reads
 * properties with types, and never a key of an array.
 */
class TriageData extends AgentResponse
{
    public SupportRequestCategory $category;

    public SupportRequestPriority $priority;

    /** The language of the writer, as an ISO 639-1 code. */
    public string $language;

    /** One sentence in English about the text of the writer. It is not trusted text: show it as plain text. */
    public string $summary;

    public bool $is_safety_report;

    /** @var list<AmountData> */
    #[MapInto(AmountData::class)]
    public array $amounts;

    /**
     * @throws TriageNotValidException when the answer is cut, refused, or does not pass the rules
     */
    public static function fromAgentResponse(StructuredAgentResponse $response): static
    {
        $meta = AgentResponseMetaData::fromAgentResponse($response);

        if (! $meta->is_complete) {
            throw new TriageNotValidException(TriageFailureReason::Cut, [], $meta);
        }

        if ($response->steps->contains(fn (Step $step): bool => $step->finishReason === FinishReason::ContentFilter)) {
            throw new TriageNotValidException(TriageFailureReason::Refused, [], $meta);
        }

        return static::fromAnswer($response->toArray(), $meta);
    }

    /**
     * Validates the array of the model with the rules of the output schema, and builds the triage from it.
     *
     * @param  array<mixed>  $answer
     *
     * @throws TriageNotValidException when the answer does not pass the rules
     */
    public static function fromAnswer(array $answer, AgentResponseMetaData $meta): static
    {
        $validator = Validator::make($answer, (new SupportRequestTriageAgent)->validationRules());

        if ($validator->fails()) {
            throw new TriageNotValidException(TriageFailureReason::NotValid, array_keys($validator->failed()), $meta);
        }

        $triage = static::fromArray($validator->validated());
        $triage->meta = $meta;

        return $triage;
    }

    /**
     * True when the model set the flag or gave the category: one of the two is sufficient.
     */
    public function isSafetyReport(): bool
    {
        return $this->is_safety_report || $this->category === SupportRequestCategory::Safety;
    }

    /**
     * Checks that each amount of the triage is a number in the text of the support request. The schema cannot
     * check this, because it does not know the text. An amount that is not in the text is invented.
     *
     * Each number of the text counts in the minor unit of a currency with two decimals, as the schema asks:
     * "90.40" and "90.4" are 9040, "113" is 11300, and "1,250.50" is 125050. Arabic-Indic digits count also.
     *
     * @throws TriageNotValidException with each amount that is not in the text
     */
    public function checkAmountsAgainst(string $text): void
    {
        $inText = self::numbersInMinorUnits($text);

        $invented = array_keys(array_filter(
            $this->amounts,
            fn (AmountData $amount): bool => ! in_array($amount->value, $inText, true),
        ));

        if ($invented !== []) {
            throw new TriageNotValidException(
                TriageFailureReason::InventedAmount,
                array_map(fn (int $index): string => "amounts.{$index}.value", $invented),
                $this->meta,
            );
        }
    }

    /**
     * @return list<int>
     */
    private static function numbersInMinorUnits(string $text): array
    {
        $text = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ]);

        preg_match_all('/\d+(?:,\d{3})*(?:\.\d+)?/', $text, $matches);

        return array_values(array_unique(array_map(
            fn (string $number): int => (int) round((float) str_replace(',', '', $number) * 100),
            $matches[0],
        )));
    }
}
