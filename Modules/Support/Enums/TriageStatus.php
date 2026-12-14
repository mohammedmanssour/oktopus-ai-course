<?php

namespace Modules\Support\Enums;

/**
 * The result of one triage run. A failed triage has no category and no priority: an admin must read its
 * support request, so the list puts it first.
 */
enum TriageStatus: string
{
    case Completed = 'completed';
    case Failed = 'failed';
}
