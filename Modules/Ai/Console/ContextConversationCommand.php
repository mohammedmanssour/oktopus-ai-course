<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Ai\Context\ContextRun;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Models\ContextStep;

/**
 * Prints one conversation that the context inspector recorded, one line for each turn: the steps, the input tokens
 * of the first step, the tokens of the turn, the share of the history, and the largest part of the context.
 *
 * The input tokens of the first step are the size of the context at the start of the turn. The share of the
 * history is an estimate from the characters, as each part of ai:context:show: the messages and the tool results
 * of the earlier turns, and the conversation summary, in each step of the turn. ai:context:show prints one turn
 * step by step.
 *
 * Two columns show the compaction of the history (CompactConversation, ADR 0023): the characters that the first
 * step of the turn did not send, and the turns that its conversation summary covers.
 *
 * The column Cached is the cache rate of the turn: the share of its input tokens that the AI provider read from the
 * prompt cache (ADR 0025). The first step of a turn can read the instructions, the tool definitions, and the history
 * that did not change since the turn before. Each later step can read the whole request of the step before it.
 */
#[Signature('ai:context:conversation
    {conversation : The id of the conversation}')]
#[Description('Show one conversation turn by turn: the steps, the tokens, the share of the history, its compaction, and the largest part of the context.')]
class ContextConversationCommand extends Command
{
    private const string Format = '%4s  %5s  %10s  %8s  %6s  %6s  %7s  %7s  %7s  %-30s  %s';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $id = (string) $this->argument('conversation');
        $rows = Str::isUuid($id) ? ContextStep::query()->where('conversation_id', $id)->get() : collect();

        if ($rows->isEmpty()) {
            $this->error(sprintf('The context inspector has no conversation with the id %s.', $id));

            return self::FAILURE;
        }

        $turns = $rows->groupBy('turn')->sortKeys()->map(fn ($steps): ContextRun => ContextRun::of($steps));
        $first = $turns->first()->first();

        $this->line(sprintf(
            'Conversation %s: %s, user %s, model %s, %s.',
            $id,
            class_basename($first->agent),
            $first->user_id ?? 'none',
            $first->model,
            $first->created_at?->format('Y-m-d H:i:s'),
        ));
        $this->line(sprintf(
            'Turns: %d. Steps: %d. Input tokens: %s. Output tokens: %s.',
            $turns->count(),
            $rows->count(),
            number_format($rows->sum('input_tokens')),
            number_format($rows->sum('output_tokens')),
        ));
        $this->line(sprintf(
            'Prompt cache: %s input tokens read, %s written. Cache rate: %s.',
            number_format($rows->sum('cache_read_tokens')),
            number_format($rows->sum('cache_write_tokens')),
            $rows->sum('input_tokens') === 0 ? '-' : number_format($rows->sum('cache_read_tokens') / $rows->sum('input_tokens') * 100, 1).'%',
        ));
        $this->newLine();
        $this->line(sprintf(self::Format, 'Turn', 'Steps', 'First step', 'Input', 'Cached', 'Output', 'History', 'Removed', 'Summary', 'Largest part', 'Run'));

        foreach ($turns as $number => $turn) {
            /** @var ContextRun $turn */
            $parts = $turn->estimatedTokensByPart();
            $history = ($parts[ContextSizes::HistoryMessages] ?? 0) + ($parts[ContextSizes::HistoryToolResults] ?? 0) + ($parts[ContextSizes::ConversationSummary] ?? 0);
            $largest = $turn->largestPart();
            $limited = count(array_filter($turn->steps, fn (ContextStep $step): bool => $step->limited)) > 0;

            $this->line(sprintf(
                self::Format,
                $number,
                count($turn->steps).($limited ? '*' : '').($turn->failedSteps() > 0 ? '!' : ''),
                number_format($turn->first()->input_tokens),
                number_format($turn->inputTokens()),
                $turn->cacheRate() === null ? '-' : number_format($turn->cacheRate() * 100, 1).'%',
                number_format($turn->outputTokens()),
                $turn->inputTokens() === 0 ? '-' : number_format($history / $turn->inputTokens() * 100, 1).'%',
                number_format($turn->first()->removed_characters),
                $turn->first()->summary_through_turn === null ? '-' : '1-'.$turn->first()->summary_through_turn,
                $largest === null ? '-' : sprintf('%s (%s%%)', $largest['part'], number_format($largest['share'] * 100, 1)),
                $turn->first()->invocation_id,
            ));
        }

        $this->newLine();
        $this->line('A * after the steps marks a turn that the context limit ended, and a ! marks a failed step. The shares are estimates: read one turn with ai:context:show and the id of its run.');
        $this->line('Removed: the characters of the history that compaction removed from the first step. Summary: the turns that its conversation summary replaces.');

        return self::SUCCESS;
    }
}
