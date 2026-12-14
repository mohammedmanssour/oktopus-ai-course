<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Data\AmountData;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use Modules\Support\Prompts\TriagePrompt;

/**
 * Writes the triage of one support request and stores it.
 *
 * The safety rule is here, in code, and not only in the instructions of the agent: a safety report always
 * has the priority urgent. The model obeys the instructions most of the time; this line obeys each time.
 *
 * The model is the model of the triage in the configuration (`support.triage.model`). A caller that compares
 * models names one for its call.
 *
 * Each call is one request to the AI provider. A call that fails stores nothing. Each call adds a row: the
 * last row of a support request is its current triage, and the rows before it show what an older version of
 * the instructions decided. The triage changes nothing in the support request.
 */
class TriageSupportRequest
{
    use AsFake,
        AsObject;

    public function handle(SupportRequest $supportRequest, ?string $model = null): SupportRequestTriage
    {
        $data = WriteTriage::make()->handle(
            TriagePrompt::for($supportRequest),
            $model ?? config('support.triage.model'),
        );

        $isSafetyReport = $data->isSafetyReport();
        $priority = $isSafetyReport ? SupportRequestPriority::Urgent : $data->priority;

        $triage = SupportRequestTriage::query()->create([
            'support_request_id' => $supportRequest->id,
            'category' => $data->category,
            'priority' => $priority,
            'language' => $data->language,
            'summary' => $data->summary,
            'is_safety_report' => $isSafetyReport,
            'amounts' => array_map(fn (AmountData $amount): array => $amount->toArray(), $data->amounts),
            'model' => $data->meta->model,
            'input_tokens' => $data->meta->input_tokens,
            'output_tokens' => $data->meta->output_tokens,
            'instructions_version' => (new SupportRequestTriageAgent)->instructionsVersion(),
        ]);

        Log::info('The model wrote a triage.', [
            'support_request_id' => $supportRequest->id,
            'triage_id' => $triage->id,
            'category' => $triage->category->value,
            'priority' => $triage->priority->value,
            'priority_of_the_model' => $data->priority->value,
            'is_safety_report' => $triage->is_safety_report,
            'instructions_version' => $triage->instructions_version,
            'model' => $triage->model,
            'input_tokens' => $triage->input_tokens,
            'output_tokens' => $triage->output_tokens,
        ]);

        return $triage;
    }
}
