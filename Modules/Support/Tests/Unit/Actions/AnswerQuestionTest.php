<?php

namespace Modules\Support\Tests\Unit\Actions;

use Laravel\Ai\Prompts\AgentPrompt;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Agents\SupportAgent;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerQuestionTest extends TestCase
{
    #[Test]
    public function without_a_model_the_call_uses_the_default_model_of_the_provider(): void
    {
        SupportAgent::fake(['The final fare uses the real time of the trip.']);

        $answer = AnswerQuestion::make()->handle('Why is my fare higher?');

        $this->assertSame('The final fare uses the real time of the trip.', $answer->text);
        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === config('ai.providers.anthropic.models.text.default'));
    }

    #[Test]
    public function a_model_changes_the_model_of_this_call(): void
    {
        SupportAgent::fake(['The final fare uses the real time of the trip.']);

        AnswerQuestion::make()->usingModel('claude-haiku-5-5')->handle('Why is my fare higher?');

        SupportAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'claude-haiku-5-5');
    }
}
