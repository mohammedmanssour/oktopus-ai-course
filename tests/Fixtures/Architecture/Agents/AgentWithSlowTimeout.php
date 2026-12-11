<?php

namespace Tests\Fixtures\Architecture\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Breaks the "each agent has an output limit and a timeout" rule on purpose: its timeout is the time limit of a request, not below it.
 */
#[MaxTokens(1000)]
#[Timeout(30)]
class AgentWithSlowTimeout implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return '';
    }
}
