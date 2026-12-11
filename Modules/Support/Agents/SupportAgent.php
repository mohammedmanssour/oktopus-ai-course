<?php

namespace Modules\Support\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Answers one question of a user. It knows no trip, no tariff and no rule of Oktopus: it has only its instructions.
 *
 * MaxTokens is the most the model may write in one answer; without it the SDK lets Anthropic write 64,000 tokens.
 * Timeout is the seconds the app waits for the AI provider. It must stay below the time limit of a request
 * (`max_execution_time` in config/octane.php, 30 seconds): above it, PHP stops the request with a 500 first.
 */
#[MaxTokens(1000)]
#[Timeout(20)]
class SupportAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are the support assistant of Oktopus, a ride-hailing service in Dubai. Answer the question of the user in plain language.';
    }
}
