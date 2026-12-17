<?php

namespace Modules\Ai\Support;

/**
 * Where a queued AI run goes (ADR 0016): its own connection and its own queue, apart from the jobs of the trips
 * and of the billing. config/queue.php has the connection, and config/horizon.php has its workers.
 */
final class AiQueue
{
    /** The queue connection, with a `retry_after` above the timeout of its workers. */
    public const string Connection = 'ai';

    /** The queue that the workers of `supervisor-ai` read. */
    public const string Queue = 'ai';
}
