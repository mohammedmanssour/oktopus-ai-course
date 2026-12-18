<?php

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Support\Data\SupportRequestData;
use Modules\Support\Models\SupportRequest;

class StoreSupportRequestRequest extends FormRequest
{
    /**
     * The text has a size limit: the triage sends it to the AI provider, so the limit is a limit of cost also.
     * The trip is optional. The request checks only that it is a number, and CreateSupportRequest checks that
     * it is a trip of the writer.
     *
     * The body has no channel and no user: a client cannot name the app or the writer of a support request.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.SupportRequest::MaxBodyLength],
            'trip_id' => ['nullable', 'integer'],
        ];
    }

    public function toDTO(): SupportRequestData
    {
        return SupportRequestData::fromRequest($this);
    }
}
