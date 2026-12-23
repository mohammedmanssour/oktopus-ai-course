<?php

namespace Modules\Support\Evals;

use Laravel\Ai\Ai;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\WriteTriage;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Data\AmountData;
use Modules\Support\Data\TriageData;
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

    public static function name(): string
    {
        return 'triage';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile(module_path('Support', self::DatasetPath));
    }

    public function modelKind(): ModelKind
    {
        return ModelKind::Text;
    }

    public function instructionsVersion(): string
    {
        return (new SupportRequestTriageAgent)->instructionsVersion();
    }

    /**
     * Without a model, the eval uses the model of the triage in the configuration, as TriageSupportRequest
     * does: it measures what production runs. Without that, the agent uses the default model of the AI
     * provider, and the run stores that name.
     */
    public function model(?string $model): string
    {
        return $model ?? config('support.triage.model') ?? Ai::textProvider()->defaultTextModel();
    }

    public function task(EvalCase $case, ?string $model): Output
    {
        try {
            $triage = WriteTriage::make()->handle(TriagePrompt::for(self::supportRequest($case)), $model ?? config('support.triage.model'));
        } catch (TriageNotValidException $exception) {
            return Output::notValid(
                $exception->reason->value.($exception->fields === [] ? '' : ' ('.implode(', ', $exception->fields).')'),
                $exception->meta->input_tokens,
                $exception->meta->output_tokens,
                $exception->meta->invocation_id,
                $exception->meta->steps,
                $exception->meta->cache_read_tokens,
                $exception->meta->cache_write_tokens,
            );
        } catch (AiProviderTimeoutException|AiProviderUnavailableException $exception) {
            return Output::error($exception->getMessage());
        }

        return Output::of(
            [...$this->value($triage), 'summary' => $triage->summary],
            $triage->meta->input_tokens,
            $triage->meta->output_tokens,
            invocationId: $triage->meta->invocation_id,
            steps: $triage->meta->steps,
            cacheReadTokens: $triage->meta->cache_read_tokens,
            cacheWriteTokens: $triage->meta->cache_write_tokens,
        );
    }

    /**
     * Four fields have one correct value. The amounts are a list, and the model writes them in the sequence of
     * the text of the support request, so they compare in any order.
     */
    public function scorers(): array
    {
        return [
            ExactMatch::field('category'),
            ExactMatch::field('priority'),
            ExactMatch::field('language'),
            ExactMatch::field('is_safety_report'),
            Equals::field('amounts'),
        ];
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
     * The value of each scored field in the answer of the model, in the form of the dataset. The scorers compare
     * them with the expected values of the case. The output has the summary also, so a run stores it, but no
     * scorer reads it.
     *
     * @return array<string, mixed>
     */
    private function value(TriageData $triage): array
    {
        return [
            'category' => $triage->category->value,
            'priority' => $triage->priority->value,
            'language' => $triage->language,
            'is_safety_report' => $triage->is_safety_report,
            'amounts' => array_map(fn (AmountData $amount): int => $amount->value, $triage->amounts),
        ];
    }
}
