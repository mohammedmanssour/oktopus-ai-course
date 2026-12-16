<?php

namespace Modules\Support\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Modules\Support\Agents\Concerns\ReadsInstructionsFile;
use Modules\Support\Tools\ListTrips;
use Modules\Support\Tools\LookupPayments;
use Modules\Support\Tools\LookupTrip;
use Modules\Users\Models\User;

/**
 * Answers a rider or a driver who asks for help. It has its instructions, the prompt, and the tools that read
 * the data of one user: with a user, it reads the trips and the payments of that user; without one, it knows
 * no trip and no payment.
 *
 * The user comes from the action that builds the agent, and each tool starts at that user (ADR 0014). The
 * model never selects the user: it writes the arguments of a tool call, and an argument is not a credential.
 * In the questions route the user is the user of the request. In the draft flow it is the writer of the
 * support request, not the admin who asked.
 *
 * The instructions are a file, so a change of them is a change in version control with its own review.
 * instructionsVersion() names the text that wrote an answer.
 *
 * MaxTokens is the most the model may write in one answer; without it the SDK lets Anthropic write 64,000 tokens.
 * Timeout is the seconds the app waits for the AI provider, for each step. It must stay below the time limit of a
 * request (`max_execution_time` in config/octane.php, 30 seconds): above it, PHP stops the request with a 500 first.
 */
#[MaxTokens(2000)]
#[Timeout(20)]
class SupportAgent implements Agent, HasTools
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/support-agent.md';

    public function __construct(private readonly ?User $user = null) {}

    /**
     * The tools of the agent, each built for the user. An agent without a user has no tools.
     *
     * @return list<Tool>
     */
    public function tools(): iterable
    {
        if ($this->user === null) {
            return [];
        }

        return [new LookupTrip($this->user), new ListTrips($this->user), new LookupPayments($this->user)];
    }
}
