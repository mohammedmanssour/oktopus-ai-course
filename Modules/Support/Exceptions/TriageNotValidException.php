<?php

namespace Modules\Support\Exceptions;

use Modules\Support\Data\AgentResponseMetaData;
use Modules\Support\Enums\TriageFailureReason;
use RuntimeException;

/**
 * The answer of SupportRequestTriageAgent is not a triage that the app can use. TriageSupportRequest catches
 * it: it tries one time more, and then stores a failed triage.
 *
 * It has the reason, the names of the fields that failed, and the usage of the answer, because the answer
 * cost money also when it is not valid. It has no value of a field and no text of the writer, so it is safe
 * to write to a log.
 */
class TriageNotValidException extends RuntimeException
{
    /**
     * @param  list<string>  $fields  the names of the fields that failed, such as `summary` or `amounts.1.value`
     */
    public function __construct(
        public readonly TriageFailureReason $reason,
        public readonly array $fields,
        public readonly AgentResponseMetaData $meta,
    ) {
        parent::__construct(sprintf(
            'The triage is not valid: %s%s.',
            $reason->value,
            $fields === [] ? '' : ' ('.implode(', ', $fields).')',
        ));
    }
}
