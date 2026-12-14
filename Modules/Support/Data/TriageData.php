<?php

namespace Modules\Support\Data;

use Laravel\Ai\Responses\StructuredAgentResponse;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use MohammedManssour\DTO\Support\MapInto;

/**
 * The triage of one support request, as the model wrote it.
 *
 * fromAgentResponse() is the boundary between the model and the app: the only place that reads the array of
 * the model. It changes each string of an enum field into its case, and a value that is not a case stops it
 * with a ValueError. Code behind the boundary reads properties with types, and never a key of an array.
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

    public static function fromAgentResponse(StructuredAgentResponse $response): static
    {
        return static::fromArray($response->toArray())->enrichWithMetaData($response);
    }

    /**
     * True when the model set the flag or gave the category: one of the two is sufficient.
     */
    public function isSafetyReport(): bool
    {
        return $this->is_safety_report || $this->category === SupportRequestCategory::Safety;
    }
}
