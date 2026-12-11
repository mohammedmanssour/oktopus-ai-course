<?php

namespace Tests\Fixtures\Architecture\Agents;

use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Breaks the "each agent has an output limit and a timeout" rule on purpose: it has no MaxTokens.
 */
#[Timeout(20)]
class AgentWithoutOutputLimit implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return '';
    }
}
