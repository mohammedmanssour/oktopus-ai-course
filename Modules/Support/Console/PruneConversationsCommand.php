<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Modules\Support\Actions\DeleteConversation;
use Modules\Support\Exceptions\ConversationBusyException;
use Modules\Support\Models\StoredConversation;

/**
 * Deletes the stored conversations that Oktopus does not keep (ADR 0027), each with DeleteConversation:
 *
 * - A conversation whose last turn is older than `support.conversations.retention_days`. A stored conversation
 *   holds personal data and trip data, and Oktopus does not keep it for all time.
 * - A conversation with no message that is older than one day. A turn that failed before its first step leaves the
 *   row of the conversation with no message (StartConversation writes the row before the run).
 *
 * The scheduler runs the command each day. A conversation with a run in progress is skipped, and the next run
 * deletes it. The command makes no request to the AI provider.
 */
#[Signature('support:conversations:prune')]
#[Description('Delete the stored conversations after the retention period, and the conversations with no message.')]
class PruneConversationsCommand extends Command
{
    /** The hours that a conversation with no message stays: a client can still send its first turn again. */
    public const int EmptyHours = 24;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = (int) config('support.conversations.retention_days');

        if ($days < 1) {
            $this->error('support.conversations.retention_days must be a number of days above zero.');

            return self::FAILURE;
        }

        $this->line("Retention period: {$days} days after the last turn.");

        [$expired, $expiredBusy] = $this->deleteEach(StoredConversation::query()
            ->has('messages')
            ->where('updated_at', '<', now()->subDays($days)));

        [$empty, $emptyBusy] = $this->deleteEach(StoredConversation::query()
            ->doesntHave('messages')
            ->where('created_at', '<', now()->subHours(self::EmptyHours)));

        $this->line(sprintf('Deleted conversations: %d. After the retention period: %d. With no message: %d.', $expired + $empty, $expired, $empty));

        if ($expiredBusy + $emptyBusy > 0) {
            $this->line(sprintf('Conversations with a run in progress: %d. The next run deletes them.', $expiredBusy + $emptyBusy));
        }

        return self::SUCCESS;
    }

    /**
     * @param  Builder<StoredConversation>  $query
     * @return array{int, int} the deleted conversations, and the conversations with a run in progress
     */
    private function deleteEach(Builder $query): array
    {
        $deleted = 0;
        $busy = 0;

        foreach ($query->lazyById(100) as $stored) {
            try {
                DeleteConversation::make()->handle($stored);
                $deleted++;
            } catch (ConversationBusyException) {
                $busy++;
            }
        }

        return [$deleted, $busy];
    }
}
