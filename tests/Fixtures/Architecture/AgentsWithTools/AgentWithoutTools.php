<?php

namespace Tests\Fixtures\Architecture\AgentsWithTools;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Has no tools, so it has one step and needs no step limit.
 */
#[MaxTokens(500)]
#[Timeout(10)]
final class AgentWithoutTools implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer.';
    }
}
