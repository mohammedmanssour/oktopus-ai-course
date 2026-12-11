<?php

namespace Tests\Fixtures\Architecture\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Breaks the "each agent has an output limit and a timeout" rule on purpose: it has no Timeout.
 */
#[MaxTokens(1000)]
class AgentWithoutTimeout implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return '';
    }
}
