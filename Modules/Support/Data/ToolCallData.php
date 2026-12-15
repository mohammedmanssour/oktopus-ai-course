<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * One tool call of the model: the tool it named and the arguments it wrote. The eval scores both.
 */
class ToolCallData
{
    use AsDTO;

    public string $name;

    /** @var array<string, mixed> */
    public array $arguments = [];
}
