<?php

namespace Modules\Support\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Modules\Support\Agents\Concerns\ReadsInstructionsFile;

/**
 * Answers a rider or a driver who asks for help. It has its instructions and the prompt, and no data of Oktopus:
 * it knows no trip and no payment.
 *
 * The instructions are a file, so a change of them is a change in version control with its own review.
 * instructionsVersion() names the text that wrote an answer.
 *
 * MaxTokens is the most the model may write in one answer; without it the SDK lets Anthropic write 64,000 tokens.
 * Timeout is the seconds the app waits for the AI provider. It must stay below the time limit of a request
 * (`max_execution_time` in config/octane.php, 30 seconds): above it, PHP stops the request with a 500 first.
 */
#[MaxTokens(2000)]
#[Timeout(20)]
class SupportAgent implements Agent
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/support-agent.md';
}
