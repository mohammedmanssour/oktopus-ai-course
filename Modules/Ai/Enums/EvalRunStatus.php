<?php

namespace Modules\Ai\Enums;

/**
 * How a run of an eval ended.
 */
enum EvalRunStatus: string
{
    /** Each case of the run got its request. A run with provider errors is completed also: the errors are counted. */
    case Completed = 'completed';

    /** The run stopped before its last case, at the cost limit of a run. Its score covers the cases it ran. */
    case StoppedAtLimit = 'stopped_at_limit';
}
