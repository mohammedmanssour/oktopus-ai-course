<?php

namespace Tests\Fixtures\Architecture\AgentsWithMiddleware;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Breaks the rule: it has no middleware, so the inspector records none of its steps.
 */
#[MaxTokens(500)]
#[Timeout(10)]
final class AgentWithoutMiddleware implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer.';
    }
}
