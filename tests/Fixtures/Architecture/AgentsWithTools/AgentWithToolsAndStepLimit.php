<?php

namespace Tests\Fixtures\Architecture\AgentsWithTools;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/**
 * Obeys the "an agent with tools names its step limit" rule: it has tools and a MaxSteps attribute.
 */
#[MaxTokens(500)]
#[Timeout(10)]
#[MaxSteps(3)]
final class AgentWithToolsAndStepLimit implements Agent, HasTools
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
