<?php

namespace Modules\Support\Enums;

/**
 * How soon an admin must read a support request. The triage of a support request names one priority.
 *
 * The cases are the permitted values of the output schema of SupportRequestTriageAgent, and the instructions
 * of that agent give the meaning of each one. A new case needs its meaning there: a test compares the two.
 */
enum SupportRequestPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    /**
     * The place of the priority in the sequence: a higher rank is read first. The list of the admin and the
     * command support:triage sort by it, so the sequence has one source. A new case does not pass PHPStan
     * until it has a rank here.
     *
     * The list puts a support request that has no usable triage above each rank: the highest rank plus one.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Low => 1,
            self::Normal => 2,
            self::High => 3,
            self::Urgent => 4,
        };
    }
}
