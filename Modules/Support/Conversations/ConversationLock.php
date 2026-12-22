<?php

namespace Modules\Support\Conversations;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Modules\Support\Exceptions\ConversationBusyException;

/**
 * One run at a time for each conversation (ADR 0026). A stored conversation is shared state: two requests that run
 * together read the same history, and each one writes a turn with the same number. The second request gets a 409
 * with the code `conversation_busy`, and the model gets no request.
 *
 * The caller takes the lock before it reads the history: a history read before the lock can miss the turn of the
 * run that holds it. The caller releases the lock when the stream ends, for each reason. The lifetime is the last
 * guard, for a process that stops before it releases: it is above the worst case of a run, 5 steps of 20 seconds.
 *
 * isHeld() tells a reader that a run is in progress, without the lock: the transcript gives it as `is_running`, and
 * the client polls until the run ends (ADR 0028).
 */
final class ConversationLock
{
    public const int Seconds = 120;

    private function __construct(private readonly Lock $lock) {}

    /**
     * Takes the lock of the conversation.
     *
     * @throws ConversationBusyException when a run of the conversation holds it
     */
    public static function take(string $conversationId): self
    {
        $lock = Cache::lock(self::key($conversationId), self::Seconds);

        if (! $lock->get()) {
            throw new ConversationBusyException;
        }

        return new self($lock);
    }

    /**
     * True while a run of the conversation holds the lock.
     */
    public static function isHeld(string $conversationId): bool
    {
        $lock = Cache::lock(self::key($conversationId), self::Seconds);
        assert($lock instanceof \Illuminate\Cache\Lock);

        return $lock->isLocked();
    }

    /**
     * Releases the lock. A second call does nothing.
     */
    public function release(): void
    {
        $this->lock->release();
    }

    private static function key(string $conversationId): string
    {
        return 'support:conversation:'.$conversationId;
    }
}
