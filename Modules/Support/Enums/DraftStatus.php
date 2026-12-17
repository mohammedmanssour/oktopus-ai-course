<?php

namespace Modules\Support\Enums;

/**
 * Where the run of one draft answer is. A draft starts as pending, before a worker has its run. The worker
 * completes it with the text, or marks it failed with a reason. A draft never leaves completed or failed.
 */
enum DraftStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
