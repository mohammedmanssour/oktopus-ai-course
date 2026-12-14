<?php

namespace Modules\Support\Data;

use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The filter of the support request list of an admin. A value that is null does not filter.
 */
class SupportRequestFilterData
{
    use AsDTO;

    public ?SupportRequestCategory $category = null;

    public ?SupportRequestPriority $priority = null;
}
