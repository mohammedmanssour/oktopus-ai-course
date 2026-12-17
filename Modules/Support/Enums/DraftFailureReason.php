<?php

namespace Modules\Support\Enums;

use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Laravel\Ai\Exceptions\AiException;
use Throwable;

/**
 * Why the queued run of a draft answer gave no text. The admin sees the reason, and never the error itself:
 * the error is in the log and in the failed jobs of Horizon.
 */
enum DraftFailureReason: string
{
    /** The AI provider refused the request, failed, or did not answer in time. */
    case ProviderError = 'provider_error';

    /** The worker stopped the run at its timeout, or the worker died during the run. */
    case WorkerStopped = 'worker_stopped';

    /** The queue did not accept the run, so no worker started it. */
    case NotQueued = 'not_queued';

    /** Each other error: a defect in the code of Oktopus. */
    case Error = 'error';

    /**
     * The reason for the exception that failed the job of the run. The exception of a timeout
     * (TimeoutExceededException) is a MaxAttemptsExceededException.
     */
    public static function fromException(Throwable $exception): self
    {
        return match (true) {
            $exception instanceof AiException, $exception instanceof RequestException => self::ProviderError,
            $exception instanceof MaxAttemptsExceededException => self::WorkerStopped,
            default => self::Error,
        };
    }
}
