<?php

namespace Modules\Support\Enums;

use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Throwable;

/**
 * Why a support request has no usable triage. The first four reasons are about an answer of the model that
 * the app did not accept. The last two are about a queued run that got no answer at all.
 */
enum TriageFailureReason: string
{
    /** The answer reached the output limit, so its JSON is cut. The SDK gives an empty array. */
    case Cut = 'cut';

    /** The AI provider stopped the answer and refused to write it. The SDK gives an empty array. */
    case Refused = 'refused';

    /** The answer does not obey the rules of the output schema: a key is missing, or a value is outside a limit. */
    case NotValid = 'not_valid';

    /** The answer has an amount that is not in the text of the support request. */
    case InventedAmount = 'invented_amount';

    /** The AI provider refused each try of the queued run, failed, or did not answer in time. */
    case ProviderError = 'provider_error';

    /** Each other error of the queued run: a defect in the code of Oktopus, or a worker that stopped. */
    case Error = 'error';

    /**
     * The reason for the exception that failed the job of a queued triage.
     */
    public static function fromException(Throwable $exception): self
    {
        return match (true) {
            $exception instanceof AiProviderUnavailableException, $exception instanceof AiProviderTimeoutException => self::ProviderError,
            default => self::Error,
        };
    }

    /**
     * The reasons of a run that got no answer of the model. A new run can give a triage, when the cause is gone:
     * support:triage takes these support requests again.
     *
     * @return list<self>
     */
    public static function withoutAnAnswer(): array
    {
        return [self::ProviderError, self::Error];
    }
}
