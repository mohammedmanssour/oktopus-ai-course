<?php

namespace Tests\Fixtures\Architecture\AgentsWithMiddleware;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Promptable;
use Modules\Ai\Middleware\AnswerOnTheLastStep;
use Modules\Ai\Middleware\InspectContext;

/**
 * Obeys the "the context inspector is the last middleware of each agent" rule.
 */
#[MaxTokens(500)]
#[Timeout(10)]
final class AgentWithInspectorLast implements Agent, HasMiddleware
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer.';
    }

    public function middleware(): array
    {
        return [new AnswerOnTheLastStep, new InspectContext(self::class)];
    }
}
