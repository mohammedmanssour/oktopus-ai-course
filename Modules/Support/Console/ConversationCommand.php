<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Laravel\Ai\Ai;
use Modules\Ai\Support\Pricing;
use Modules\Support\Actions\PrepareQuestion;
use Modules\Support\Actions\RunConversationScript;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\ConversationRun;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Conversations\SummaryAttempt;
use Modules\Support\Conversations\TurnResult;
use Modules\Support\Enums\ConversationStop;
use Modules\Support\Exceptions\ConversationScriptNotValidException;
use Modules\Support\Models\QuestionTokenUsage;

/**
 * Runs a conversation script against the real model, turn by turn, and prints the cost of each turn: the steps,
 * the input tokens of the first step, the tokens of the turn, and the cost. The input tokens of the first step are
 * the size of the context at the start of the turn, so the column shows how the history grows. The column Cached is
 * the cache rate of the turn: the share of its input tokens that the AI provider read from the prompt cache (ADR
 * 0025). The cost of a turn has the four prices of the model: a cached token costs less than an input token.
 *
 * The column Limit is the share of the context limit that the context uses after the turn (ContextLimit, ADR
 * 0022). A turn whose first step is above the limit does not run: the run ends with the state "conversation full",
 * as the chat route answers 409. A ! after the steps marks an answer that is not complete.
 *
 * The column Summary names the conversation summary that was made after the turn (SummarizeConversation, ADR
 * 0023): the turns that it covers, or "refused" for a summary that Oktopus did not store. The cost of a run
 * includes the summaries, with the price of their model. After the run, the command prints the notes of the
 * summaries: the notes that Oktopus stored, and the notes whose source code changed or that code dropped (ADR 0024).
 *
 * Each turn is one request to the AI provider or more, and each request sends the whole history again. So the
 * command asks before it starts, and it adds the cost of each turn: it stops before the next turn when the sum
 * reaches the cost limit of an eval run (evals.max_cost_per_run_usd, or --max-cost).
 *
 * Without --count-budget, the run uses no daily token budget, as an eval. With it, each step counts for the user
 * of the script, as in the chat route, and the run ends at the turn that the route refuses. With -v, the command
 * prints the answer of each turn as the user reads it, with its sources and each slug that the reader cannot open
 * (ADR 0035).
 *
 * Each turn runs through the action of the chat route, in a stored conversation (ADR 0026). The command deletes the
 * conversation after the run. With --keep, it stays, and the next turn of a client could continue it.
 */
#[Signature('support:conversation
    {script : The name of the script, such as omar-long}
    {--turns= : The most turns of this run, from the start of the script. Without it: each turn}
    {--model= : The model that answers. Without it: the default model of the AI provider}
    {--max-cost= : The most this run may cost, in USD. Without it: evals.max_cost_per_run_usd}
    {--count-budget : Count each step in the daily token budget of the user, as the chat route does}
    {--keep : Keep the stored conversation after the run}
    {--force : Run without a question}')]
#[Description('Run a conversation script against the model, and show the steps, the tokens, and the cost of each turn.')]
class ConversationCommand extends Command
{
    use ConfirmableTrait;

    private const string Format = '%4s  %5s  %10s  %8s  %6s  %6s  %8s  %5s  %-7s  %s';

    private Pricing $pricing;

    /**
     * Execute the console command.
     */
    public function handle(Pricing $pricing): int
    {
        $this->pricing = $pricing;

        try {
            $script = ConversationScript::named((string) $this->argument('script'));
            $user = $script->user();
        } catch (ConversationScriptNotValidException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $turns = $this->option('turns');

        if ($turns !== null && (! ctype_digit((string) $turns) || (int) $turns === 0)) {
            $this->error('The number of turns must be a number above zero.');

            return self::FAILURE;
        }

        $maxCost = $this->option('max-cost') ?? config('evals.max_cost_per_run_usd');

        if (! is_numeric($maxCost) || (float) $maxCost <= 0) {
            $this->error('The cost limit must be a number of USD above zero.');

            return self::FAILURE;
        }

        $maxCost = (float) $maxCost;
        $model = $this->option('model') ?? Ai::textProvider()->defaultTextModel();

        if (! $pricing->knows($model)) {
            $this->error(sprintf('No price is known for the model %s. Add it to Modules/Ai/config/prices.php before you run a conversation with it.', $model));

            return self::FAILURE;
        }

        $count = min(count($script->turns), $turns === null ? PHP_INT_MAX : (int) $turns);
        $countBudget = (bool) $this->option('count-budget');
        $price = $pricing->price($model);

        $this->line(sprintf(
            'Script %s, version %s: %d %s of %s in the %s, from %s.',
            $script->name,
            $script->version,
            $count,
            $count === 1 ? 'turn' : 'turns',
            $script->userEmail,
            str_replace('-', ' ', $script->channel->value),
            $script->askedAt(1, $user)->format('Y-m-d H:i'),
        ));
        $this->line(sprintf(
            'Model: %s. For one million tokens: input %s, output %s, read from the cache %s, written to the cache %s (prices read on %s).',
            $model,
            '$'.number_format($price['input'], 2),
            '$'.number_format($price['output'], 2),
            '$'.number_format($price['cache_read'], 2),
            '$'.number_format($price['cache_write'], 2),
            $price['read_on'],
        ));
        $this->line(sprintf('Cost limit of this run: %s.', $this->usd($maxCost)));
        $this->line(sprintf(
            'Context limit: %s input tokens for one step. The client warns the user from %s%% of it.',
            number_format(ContextLimit::tokens()),
            number_format((float) config('support.conversations.warn_at') * 100),
        ));

        if ($countBudget) {
            $this->line(sprintf(
                'Daily token budget of the user: %s. Used today before this run: %s.',
                number_format(PrepareQuestion::budget()),
                number_format(QuestionTokenUsage::usedToday($user)),
            ));
        }

        if (! $this->confirmToProceed(sprintf('This runs %d %s at most. Each turn makes one request to the AI provider or more, and each request sends the whole history.', $count, $count === 1 ? 'turn' : 'turns'), fn (): bool => true)) {
            return self::FAILURE;
        }

        $this->line(sprintf(self::Format, 'Turn', 'Steps', 'First step', 'Input', 'Cached', 'Output', 'Cost', 'Limit', 'Summary', 'Tools'));

        $costUsd = 0.0;

        $run = RunConversationScript::make()->handle(
            $script,
            $this->option('model'),
            $turns === null ? null : (int) $turns,
            $countBudget,
            function (TurnResult $turn) use ($pricing, $model, $maxCost, &$costUsd): bool {
                $meta = $turn->answer->meta;
                $cost = $pricing->cost($model, $meta->input_tokens, $meta->output_tokens, $meta->cache_read_tokens, $meta->cache_write_tokens);
                $costUsd += $cost + ($turn->summary?->cost($pricing) ?? 0.0);

                $this->line(sprintf(
                    self::Format,
                    $turn->turn,
                    $turn->answer->meta->steps.($turn->answer->meta->is_complete ? '' : '!'),
                    number_format($turn->firstStepInputTokens),
                    number_format($meta->input_tokens),
                    $this->percent($meta->cache_read_tokens ?? 0, $meta->input_tokens),
                    number_format($meta->output_tokens),
                    $this->usd($cost),
                    number_format($turn->contextShare * 100).'%',
                    match (true) {
                        $turn->summary === null => '-',
                        $turn->summary->summary === null => 'refused',
                        default => '1-'.$turn->summary->summary->through_turn,
                    },
                    $turn->tools() === [] ? '-' : implode(', ', $turn->tools()),
                ));

                if ($this->output->isVerbose()) {
                    $this->line($turn->answer->text);
                    $this->line('Sources: '.($turn->answer->sources === [] ? 'none' : implode(', ', $turn->answer->sourceSlugs())).'.');

                    if ($turn->answer->unknown_sources !== []) {
                        $this->line('Not shown, the reader cannot open them: '.implode(', ', $turn->answer->unknown_sources).'.');
                    }

                    if ($turn->answer->unretrieved_sources !== []) {
                        $this->line('Not shown, the turn did not retrieve them: '.implode(', ', $turn->answer->unretrieved_sources).'.');
                    }

                    if ($turn->answer->no_answer) {
                        $this->line('No answer: the assistant refused, and the app shows the way to a support request.');
                    }

                    $this->newLine();
                }

                return $costUsd < $maxCost;
            },
            (bool) $this->option('keep'),
        );

        $this->newLine();
        $this->summary($run, $costUsd, $maxCost);

        if ($countBudget) {
            $this->line(sprintf('Used today after this run: %s of %s tokens.', number_format(QuestionTokenUsage::usedToday($user)), number_format(PrepareQuestion::budget())));
        }

        return $run->stop === null ? self::SUCCESS : self::FAILURE;
    }

    private function summary(ConversationRun $run, float $costUsd, float $maxCost): void
    {
        $stop = match ($run->stop) {
            null => null,
            ConversationStop::Full => sprintf('Stopped before turn %d: the conversation is full. The chat route answers 409 with the code conversation_full: "%s"', $run->lastTurn() + 1, $run->stopMessage),
            ConversationStop::TokenBudget => sprintf('Stopped before turn %d, at the daily token budget. The chat route answers 429: "%s"', $run->lastTurn() + 1, $run->stopMessage),
            ConversationStop::ProviderError => sprintf('Stopped at turn %d, on an error of the AI provider: %s', $run->lastTurn() + 1, $run->stopMessage),
            ConversationStop::Caller => sprintf('Stopped at the cost limit: %s after turn %d. The limit is %s.', $this->usd($costUsd), $run->lastTurn(), $this->usd($maxCost)),
        };

        if ($stop !== null) {
            $this->line($stop);
        }

        $summaries = $run->summaries();
        $summaryCost = $this->summaryCost($summaries);

        $this->line(sprintf(
            'Turns: %d of %d. Steps: %d. Input tokens: %s. Output tokens: %s. Cost: %s.',
            $run->lastTurn(),
            $run->scriptTurns,
            $run->steps(),
            number_format($run->inputTokens()),
            number_format($run->outputTokens()),
            $this->usd($costUsd - $summaryCost),
        ));
        $this->line(sprintf(
            'Prompt cache: %s input tokens read (cache rate %s), and %s written.',
            number_format($run->cacheReadTokens()),
            $this->percent($run->cacheReadTokens(), $run->inputTokens()),
            number_format($run->cacheWriteTokens()),
        ));

        if ($summaries !== []) {
            $this->line(sprintf(
                'Conversation summaries: %d, %d stored. Input tokens: %s. Output tokens: %s. Cost: %s, with %s. The cost of the run with the summaries: %s.',
                count($summaries),
                count(array_filter($summaries, fn (SummaryAttempt $attempt): bool => $attempt->summary !== null)),
                number_format(array_sum(array_map(fn (SummaryAttempt $attempt): int => $attempt->inputTokens, $summaries))),
                number_format(array_sum(array_map(fn (SummaryAttempt $attempt): int => $attempt->outputTokens, $summaries))),
                $this->usd($summaryCost),
                implode(', ', array_unique(array_map(fn (SummaryAttempt $attempt): string => $attempt->model, $summaries))),
                $this->usd($costUsd),
            ));
            $this->line(sprintf(
                'Conversation notes: %d stored. Code changed the source of %d, and dropped %d.',
                array_sum(array_map(fn (SummaryAttempt $attempt): int => $attempt->notes, $summaries)),
                array_sum(array_map(fn (SummaryAttempt $attempt): int => $attempt->notesChanged, $summaries)),
                array_sum(array_map(fn (SummaryAttempt $attempt): int => $attempt->notesDropped, $summaries)),
            ));
        }

        if ($run->turns !== []) {
            $first = $run->turns[0];
            $last = $run->turns[count($run->turns) - 1];

            $warned = array_values(array_filter($run->turns, fn (TurnResult $turn): bool => $turn->isAlmostFull()));

            $this->line($warned === []
                ? 'No turn passed the soft threshold of the context limit.'
                : sprintf('The context passed the soft threshold after turn %d: the client warns the user from that turn (isAlmostFull).', $warned[0]->turn));

            $this->line(sprintf(
                'The context at the start of a turn: %s input tokens in turn %d, and %s in turn %d. The largest step: %s.',
                number_format($first->firstStepInputTokens),
                $first->turn,
                number_format($last->firstStepInputTokens),
                $last->turn,
                number_format($run->largestStepInputTokens()),
            ));
        }

        $this->line(sprintf('Conversation %s. Read its turns with ai:context:conversation %s.', $run->conversationId, $run->conversationId));
    }

    /**
     * The cost of the requests for a conversation summary, each at the price of its model.
     *
     * @param  list<SummaryAttempt>  $summaries
     */
    private function summaryCost(array $summaries): float
    {
        return array_sum(array_map(fn (SummaryAttempt $attempt): float => $attempt->cost($this->pricing), $summaries));
    }

    /**
     * A share as a percent with one decimal, or "-" when the whole is zero.
     */
    private function percent(int $part, int $whole): string
    {
        return $whole === 0 ? '-' : number_format($part / $whole * 100, 1).'%';
    }

    private function usd(float $amount): string
    {
        return '$'.number_format($amount, 4);
    }
}
