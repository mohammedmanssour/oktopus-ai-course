<?php

namespace Modules\Support\Conversations;

/**
 * One turn of a conversation script: the text that the user writes, the minutes after the turn before it, and the
 * change of the demo data that the runner makes before the turn, if any (ScriptChange).
 */
final readonly class ScriptTurn
{
    /**
     * @param  array<string, mixed>  $expected  the checks of the answer of this turn, for the eval `conversation`; empty for a turn without a check
     */
    public function __construct(
        public string $text,
        public int $afterMinutes = 0,
        public array $expected = [],
        public ?ScriptChange $before = null,
    ) {}
}
