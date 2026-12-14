<?php

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Modules\Support\Data\SupportRequestFilterData;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;

/**
 * The filter of the support request list: one category, one priority, the two, or none.
 *
 * The rules read the cases of the enums of the triage. A value that is not a case gives a 422: an empty list
 * would tell the admin that no such support request exists.
 */
class IndexSupportRequestsRequest extends FormRequest
{
    /**
     * @return array<string, array<int, string|Enum>>
     */
    public function rules(): array
    {
        return [
            'category' => ['sometimes', Rule::enum(SupportRequestCategory::class)],
            'priority' => ['sometimes', Rule::enum(SupportRequestPriority::class)],
        ];
    }

    public function toDTO(): SupportRequestFilterData
    {
        return SupportRequestFilterData::fromRequest($this);
    }
}
