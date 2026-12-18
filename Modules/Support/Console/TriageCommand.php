<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;

/**
 * Writes a triage for each support request that waits for one, in the sequence of their ids. Each triage is one
 * request to the AI provider, and two after an answer that is not valid. So the command states the number of
 * support requests and asks before it starts in production.
 *
 * A new support request gets its triage on the AI queue (TriageNewSupportRequest), so this command is not the
 * usual path. It is the backfill: for the support requests from before the queued triage, and after a long outage
 * of the AI provider, for the ones whose queued run failed without an answer (provider_error, error).
 *
 * An error of the AI provider does not stop the run: its support request stays as it is, the next run takes it
 * again, and the command exits with a failure code. A triage that failed because the answer was not valid is
 * stored, and the next run does not take it again: the list of the admin shows it first, and an admin can ask
 * for a new triage. A second run makes no request for a support request that has a completed triage.
 */
#[Signature('support:triage
    {--limit= : The most support requests of this run. Without it: each support request that waits for a triage}
    {--model= : The model that writes the triages. Without it: the model of the triage in the configuration}
    {--force : Run in production without a question}')]
#[Description('Write a triage for each support request that waits for one, and show the priority and the tokens of each.')]
class TriageCommand extends Command
{
    use ConfirmableTrait;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $limit = $this->option('limit');

        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit === 0)) {
            $this->error('The limit must be a number above zero.');

            return self::FAILURE;
        }

        $waiting = SupportRequest::query()->waitingForTriage()->count();
        $count = $limit === null ? $waiting : min($waiting, (int) $limit);

        if ($count === 0) {
            $this->info('Each support request has a triage.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed("This makes {$count} requests to the AI provider.")) {
            return self::FAILURE;
        }

        $priorities = [];
        $afterARetry = 0;
        $failed = 0;
        $errors = 0;
        $inputTokens = 0;
        $outputTokens = 0;

        $this->line(sprintf('%7s  %-18s  %-8s  %-6s  %5s  %6s  %6s', 'Request', 'Category', 'Priority', 'Safety', 'Calls', 'Input', 'Output'));

        foreach (SupportRequest::query()->waitingForTriage()->lazyById(100)->take($count) as $supportRequest) {
            try {
                $triage = TriageSupportRequest::make()->handle($supportRequest, $this->option('model'));
            } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
                $this->line(sprintf('%7d  ERROR: %s', $supportRequest->id, $exception->getMessage()));
                $errors++;

                continue;
            }

            $this->line(sprintf(
                '%7d  %-36s  %5d  %6d  %6d',
                $supportRequest->id,
                $this->describe($triage),
                $triage->attempts,
                $triage->input_tokens,
                $triage->output_tokens,
            ));

            $inputTokens += $triage->input_tokens;
            $outputTokens += $triage->output_tokens;

            if ($triage->status === TriageStatus::Failed || $triage->priority === null) {
                $failed++;

                continue;
            }

            $priorities[] = $triage->priority;
            $afterARetry += $triage->attempts > 1 ? 1 : 0;
        }

        $this->newLine();
        $this->line(sprintf(
            'Triages: %d. Completed: %d (%d after a retry). Failed: %d. Provider errors: %d.',
            count($priorities) + $failed,
            count($priorities),
            $afterARetry,
            $failed,
            $errors,
        ));
        $this->line(sprintf('Input tokens: %s. Output tokens: %s.', number_format($inputTokens), number_format($outputTokens)));
        $this->line($this->countForEachPriority($priorities));

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The category, the priority and the safety flag of a completed triage, in their columns. For a failed
     * triage: the reason and the fields that failed.
     */
    private function describe(SupportRequestTriage $triage): string
    {
        if ($triage->status === TriageStatus::Failed) {
            return sprintf(
                'FAILED: %s%s',
                $triage->failure_reason?->value,
                $triage->failed_fields ? ' ('.implode(', ', $triage->failed_fields).')' : '',
            );
        }

        return sprintf(
            '%-18s  %-8s  %-6s',
            $triage->category?->value,
            $triage->priority?->value,
            $triage->is_safety_report ? 'yes' : '',
        );
    }

    /**
     * The number of triages of each priority, the highest rank first: "urgent: 2, high: 9, normal: 12, low: 1".
     *
     * @param  list<SupportRequestPriority>  $priorities
     */
    private function countForEachPriority(array $priorities): string
    {
        return collect(SupportRequestPriority::cases())
            ->sortByDesc(fn (SupportRequestPriority $priority): int => $priority->rank())
            ->map(fn (SupportRequestPriority $priority): string => sprintf(
                '%s: %d',
                $priority->value,
                count(array_filter($priorities, fn (SupportRequestPriority $given): bool => $given === $priority)),
            ))
            ->implode(', ');
    }
}
