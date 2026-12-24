<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The chunks of one document that hold only a part of a table or of a list (ChunkCuts).
 */
class ChunkCutsData
{
    use AsDTO;

    /** The chunks that hold a row of a table and not the header row of that table. */
    public int $tables = 0;

    /** The chunks that hold an item of a list and not the whole list. */
    public int $lists = 0;
}
