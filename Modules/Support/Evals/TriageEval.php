<?php

namespace Modules\Support\Evals;

use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\CaseResult;
use Modules\Ai\Evals\Check;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Support\Actions\WriteTriage;
use Modules\Support\Data\AmountData;
use Modules\Support\Data\TriageData;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Exceptions\TriageNotValidException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Prompts\TriagePrompt;
use Modules\Users\Enums\Channel;

/**
 * Measures how often SupportRequestTriageAgent writes the correct category, priority, language, safety flag
 * and amounts. The dataset has the support requests of the demo data and the edge cases, each with the
 * values that an admin expects.
 *
 * The eval scores the answer of the model, from WriteTriage, and not the stored triage of TriageSupportRequest.
 * The safety rule and the retry of that action are code, and fast tests prove them. If the eval scored the
 * stored row, the code rule would hide a model that misses safety reports. For the same reason, an answer
 * that is not valid is a failed case here, and not a retry.
 *
 * The summary has no check: no code can decide if a sentence is a good summary. Module 24 adds a judge.
 */
final class TriageEval implements AgentEval
{
    public const string DatasetPath = 'resources/evals/triage.json';

    /** @var list<string> */
    public const array Fields = ['category', 'priority', 'language', 'is_safety_report', 'amounts'];

    public function name(): string
    {
        return 'triage';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile(module_path('Support', self::DatasetPath));
    }

    public function fields(): array
    {
        return self::Fields;
    }

    /**
     * Without a model, the eval uses the model of the triage in the configuration, as TriageSupportRequest
     * does: it measures what production runs.
     */
    public function run(EvalCase $case, ?string $model): CaseResult
    {
        try {
            $triage = WriteTriage::make()->handle(TriagePrompt::for(self::supportRequest($case)), $model ?? config('support.triage.model'));
        } catch (TriageNotValidException $exception) {
            return CaseResult::notValid(
                $case->id,
                $exception->reason->value.($exception->fields === [] ? '' : ' ('.implode(', ', $exception->fields).')'),
                $exception->meta->input_tokens,
                $exception->meta->output_tokens,
            );
        } catch (AiProviderTimeoutException|AiProviderUnavailableException $exception) {
            return CaseResult::error($case->id, $exception->getMessage());
        }

        return CaseResult::scored($case->id, $this->checks($case, $triage), $triage->meta->input_tokens, $triage->meta->output_tokens);
    }

    /**
     * The support request of a case, not saved: the prompt needs the channel and the text only, and the eval
     * writes no row in the data of the admins.
     */
    public static function supportRequest(EvalCase $case): SupportRequest
    {
        return new SupportRequest([
            'channel' => Channel::from((string) $case->input['channel']),
            'body' => (string) $case->input['text'],
        ]);
    }

    /**
     * One check for each field that the case expects. The amounts compare as values, in any order: the
     * sequence is the sequence of the text, and the dataset does not record it.
     *
     * @return list<Check>
     */
    private function checks(EvalCase $case, TriageData $triage): array
    {
        $actual = [
            'category' => $triage->category->value,
            'priority' => $triage->priority->value,
            'language' => $triage->language,
            'is_safety_report' => $triage->is_safety_report,
            'amounts' => array_map(fn (AmountData $amount): int => $amount->value, $triage->amounts),
        ];

        $checks = [];

        foreach (self::Fields as $field) {
            if (! $case->scores($field)) {
                continue;
            }

            $checks[] = $field === 'amounts'
                ? Check::sameValues($field, array_values(array_map(intval(...), (array) $case->expected[$field])), $actual[$field])
                : Check::equal($field, $case->expected[$field], $actual[$field]);
        }

        return $checks;
    }
}
