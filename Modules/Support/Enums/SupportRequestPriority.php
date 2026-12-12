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
}
