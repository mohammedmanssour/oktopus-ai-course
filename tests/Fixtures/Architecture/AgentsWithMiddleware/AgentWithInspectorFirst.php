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
 * Breaks the rule: the inspector is before AnswerOnTheLastStep, so it records a step that the AI provider never got.
 */
#[MaxTokens(500)]
#[Timeout(10)]
final class AgentWithInspectorFirst implements Agent, HasMiddleware
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer.';
    }

    public function middleware(): array
    {
        return [new InspectContext(self::class), new AnswerOnTheLastStep];
    }
}
