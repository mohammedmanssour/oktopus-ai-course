<?php

namespace Tests\Fixtures\Architecture\AgentsWithTools;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/**
 * Breaks the "an agent with tools names its step limit" rule on purpose: it has tools and no MaxSteps attribute.
 */
#[MaxTokens(500)]
#[Timeout(10)]
final class AgentWithToolsWithoutStepLimit implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer.';
    }

    public function tools(): iterable
    {
        return [];
    }
}
