<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;

/**
 * Writes a triage for each support request that has none, in the sequence of their ids. Each triage is one request to
 * the AI provider, so the command states the number of requests and asks before it starts in production.
 *
 * A request that fails does not stop the run: its support request stays without a triage, and the next run
 * takes it again. A second run makes no request for a support request that has a triage.
 */
#[Signature('support:triage
    {--limit= : The most support requests of this run. Without it: each support request that has no triage}
    {--model= : The model that writes the triages. Without it: the model of the triage in the configuration}
    {--force : Run in production without a question}')]
#[Description('Write a triage for each support request that has none, and show the priority and the tokens of each.')]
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

        $waiting = SupportRequest::query()->withoutTriage()->count();
        $count = $limit === null ? $waiting : min($waiting, (int) $limit);

        if ($count === 0) {
            $this->info('Each support request has a triage.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed("This makes {$count} requests to the AI provider.")) {
            return self::FAILURE;
        }

        $priorities = [];
        $failed = 0;
        $inputTokens = 0;
        $outputTokens = 0;

        $this->line(sprintf('%7s  %-18s  %-8s  %-6s  %6s  %6s', 'Request', 'Category', 'Priority', 'Safety', 'Input', 'Output'));

        foreach (SupportRequest::query()->withoutTriage()->lazyById(100)->take($count) as $supportRequest) {
            try {
                $triage = TriageSupportRequest::make()->handle($supportRequest, $this->option('model'));
            } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
                $this->line(sprintf('%7d  FAILED: %s', $supportRequest->id, $exception->getMessage()));
                $failed++;

                continue;
            }

            $this->line(sprintf(
                '%7d  %-18s  %-8s  %-6s  %6d  %6d',
                $supportRequest->id,
                $triage->category->value,
                $triage->priority->value,
                $triage->is_safety_report ? 'yes' : '',
                $triage->input_tokens,
                $triage->output_tokens,
            ));

            $priorities[] = $triage->priority;
            $inputTokens += $triage->input_tokens;
            $outputTokens += $triage->output_tokens;
        }

        $this->newLine();
        $this->line(sprintf('Triages: %d. Failed: %d.', count($priorities), $failed));
        $this->line(sprintf('Input tokens: %s. Output tokens: %s.', number_format($inputTokens), number_format($outputTokens)));
        $this->line($this->countForEachPriority($priorities));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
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
