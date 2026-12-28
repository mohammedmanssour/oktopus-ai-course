<?php

namespace Modules\Support\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\Concerns\ReadsInstructionsFile;

/**
 * Writes a hypothetical answer to a message (HyDE, ADR 0054): two or three sentences in the style of a help article. The
 * agent does not know the rules of Oktopus, so the text is invented and is often wrong. Code uses only its vector, to find
 * the real help articles (WriteHypotheticalAnswer). No user and no other model reads the text.
 *
 * The agent has no tool and reads no data of Oktopus. The result is a plain text: one value needs no schema.
 *
 * MaxTokens: 60 words have approximately 90 tokens. A text that the limit cut still has a vector of its subject.
 *
 * Thinking is off, and the timeout is 5 seconds, as in SubQuestionAgent: the user waits for this request before the first
 * text of the answer.
 */
#[MaxTokens(200)]
#[Timeout(5)]
class HypotheticalAnswerAgent implements Agent, HasMiddleware, HasProviderOptions
{
    use Promptable,
        ReadsInstructionsFile;

    public const string InstructionsPath = 'resources/prompts/hypothetical-answer-agent.md';

    /**
     * The options for the AI provider: with Anthropic, no thinking. The other AI providers get no options.
     *
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $provider === Lab::Anthropic ? ['thinking' => ['type' => 'disabled']] : [];
    }

    /**
     * The context inspector records the step.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new InspectContext(self::class)];
    }
}
