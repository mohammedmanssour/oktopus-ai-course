<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Data\AmountData;
use Modules\Support\Data\TriageData;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Exceptions\TriageNotValidException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use Modules\Support\Prompts\TriagePrompt;

/**
 * Writes the triage of one support request and stores it.
 *
 * An answer that is not valid gets one retry: the answer of a model changes from one call to the next, and a
 * loop of retries multiplies the cost when the cause does not go away. After the second answer that is not
 * valid, the action stores a failed triage. The list of the admin puts it first, so a human reads the
 * support request. No support request disappears because the model failed.
 *
 * The safety rule is here, in code, and not only in the instructions of the agent: a safety report always
 * has the priority urgent. The model obeys the instructions most of the time; this line obeys each time.
 *
 * The model is the model of the triage in the configuration (`support.triage.model`). A caller that compares
 * models names one for its call.
 *
 * An error of the AI provider stops the action and stores nothing: the support request stays without a
 * triage. Each call adds a row: the last row of a support request is its current triage, and the rows before
 * it show what an older version of the instructions decided. The triage changes nothing in the support request.
 */
class TriageSupportRequest
{
    use AsFake,
        AsObject;

    /** One request, and one retry after an answer that is not valid. */
    public const int MaxAttempts = 2;

    public function handle(SupportRequest $supportRequest, ?string $model = null): SupportRequestTriage
    {
        $prompt = TriagePrompt::for($supportRequest);
        $version = (new SupportRequestTriageAgent)->instructionsVersion();
        $failures = [];

        for ($attempt = 1; $attempt <= self::MaxAttempts; $attempt++) {
            try {
                $data = WriteTriage::make()->handle($prompt, $model ?? config('support.triage.model'));
                $data->checkAmountsAgainst($supportRequest->body);

                return $this->storeCompleted($supportRequest, $data, $failures, $version);
            } catch (TriageNotValidException $exception) {
                $failures[] = $exception;

                Log::warning('The model wrote a triage that is not valid.', [
                    'support_request_id' => $supportRequest->id,
                    'attempt' => $attempt,
                    'reason' => $exception->reason->value,
                    'fields' => $exception->fields,
                    'instructions_version' => $version,
                    'model' => $exception->meta->model,
                    'input_tokens' => $exception->meta->input_tokens,
                    'output_tokens' => $exception->meta->output_tokens,
                ]);
            }
        }

        return $this->storeFailed($supportRequest, $failures, $version);
    }

    /**
     * @param  list<TriageNotValidException>  $failures  the answers before this one that were not valid
     */
    private function storeCompleted(SupportRequest $supportRequest, TriageData $data, array $failures, string $version): SupportRequestTriage
    {
        $isSafetyReport = $data->isSafetyReport();
        $priority = $isSafetyReport ? SupportRequestPriority::Urgent : $data->priority;

        $triage = SupportRequestTriage::query()->create([
            'support_request_id' => $supportRequest->id,
            'status' => TriageStatus::Completed,
            'attempts' => count($failures) + 1,
            'category' => $data->category,
            'priority' => $priority,
            'language' => $data->language,
            'summary' => $data->summary,
            'is_safety_report' => $isSafetyReport,
            'amounts' => array_map(fn (AmountData $amount): array => $amount->toArray(), $data->amounts),
            'model' => $data->meta->model,
            'input_tokens' => $data->meta->input_tokens + $this->sum($failures, 'input_tokens'),
            'output_tokens' => $data->meta->output_tokens + $this->sum($failures, 'output_tokens'),
            'instructions_version' => $version,
        ]);

        Log::info('The model wrote a triage.', [
            'support_request_id' => $supportRequest->id,
            'triage_id' => $triage->id,
            'attempts' => $triage->attempts,
            'category' => $data->category->value,
            'priority' => $priority->value,
            'priority_of_the_model' => $data->priority->value,
            'is_safety_report' => $isSafetyReport,
            'instructions_version' => $version,
            'model' => $triage->model,
            'input_tokens' => $triage->input_tokens,
            'output_tokens' => $triage->output_tokens,
        ]);

        return $triage;
    }

    /**
     * @param  non-empty-list<TriageNotValidException>  $failures
     */
    private function storeFailed(SupportRequest $supportRequest, array $failures, string $version): SupportRequestTriage
    {
        $last = $failures[array_key_last($failures)];

        $triage = SupportRequestTriage::query()->create([
            'support_request_id' => $supportRequest->id,
            'status' => TriageStatus::Failed,
            'failure_reason' => $last->reason,
            'failed_fields' => $last->fields,
            'attempts' => count($failures),
            'model' => $last->meta->model,
            'input_tokens' => $this->sum($failures, 'input_tokens'),
            'output_tokens' => $this->sum($failures, 'output_tokens'),
            'instructions_version' => $version,
        ]);

        Log::error('The triage failed. An admin must read the support request.', [
            'support_request_id' => $supportRequest->id,
            'triage_id' => $triage->id,
            'attempts' => $triage->attempts,
            'reason' => $last->reason->value,
            'fields' => $last->fields,
            'instructions_version' => $version,
            'model' => $triage->model,
            'input_tokens' => $triage->input_tokens,
            'output_tokens' => $triage->output_tokens,
        ]);

        return $triage;
    }

    /**
     * @param  list<TriageNotValidException>  $failures
     * @param  'input_tokens'|'output_tokens'  $tokens
     */
    private function sum(array $failures, string $tokens): int
    {
        return array_sum(array_map(fn (TriageNotValidException $failure): int => $failure->meta->{$tokens}, $failures));
    }
}
