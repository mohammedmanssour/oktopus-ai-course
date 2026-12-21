<?php

namespace Modules\Ai\Tests\Unit\Middleware;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\ToolChoice;
use Laravel\Ai\Tools\Request;
use Modules\Ai\Context\StepInstruction;
use Modules\Ai\Context\Turns;
use Modules\Ai\Middleware\AnswerOnTheLastStep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerOnTheLastStepTest extends TestCase
{
    private const string Instructions = 'You are the support assistant of Oktopus.';

    #[Test]
    public function on_the_last_step_the_model_gets_no_tool_and_the_instruction_to_answer_after_the_last_message(): void
    {
        $step = $this->passedOn($this->step(isFinalStep: true));
        $last = $step->messages[array_key_last($step->messages)];

        $this->assertSame(ToolChoice::none, $step->options?->toolChoice?->mode);
        $this->assertInstanceOf(StepInstruction::class, $last);
        $this->assertSame("# Last step\n\n".AnswerOnTheLastStep::Instruction, $last->content);
        $this->assertCount(1, $step->tools);
    }

    #[Test]
    public function the_instructions_stay_the_same_so_the_last_step_reads_them_from_the_prompt_cache(): void
    {
        $step = $this->passedOn($this->step(isFinalStep: true));

        $this->assertSame(self::Instructions, $step->instructions);
    }

    #[Test]
    public function the_instruction_of_the_step_is_not_a_turn_of_the_user(): void
    {
        $step = $this->passedOn($this->step(isFinalStep: true));

        $this->assertCount(1, Turns::of($step->messages));
        $this->assertCount(2, $step->messages);
    }

    #[Test]
    public function a_step_before_the_last_one_passes_unchanged(): void
    {
        $pending = $this->step(isFinalStep: false);

        $this->assertSame($pending, $this->passedOn($pending));
    }

    #[Test]
    public function a_last_step_without_tools_passes_unchanged(): void
    {
        $pending = $this->step(isFinalStep: true, tools: []);

        $this->assertSame($pending, $this->passedOn($pending));
    }

    #[Test]
    public function the_instruction_says_that_no_tool_can_be_called_and_asks_for_what_could_not_be_checked(): void
    {
        $this->assertStringContainsString('you cannot call a tool', AnswerOnTheLastStep::Instruction);
        $this->assertStringContainsString('what you could not check', AnswerOnTheLastStep::Instruction);
    }

    /**
     * The step that the middleware gives to the next layer.
     */
    private function passedOn(PendingStep $pending): PendingStep
    {
        $passed = null;

        (new AnswerOnTheLastStep)->handle($pending, function (PendingStep $step) use (&$passed): StepResult {
            $passed = $step;

            return StepResult::stop();
        });

        $this->assertInstanceOf(PendingStep::class, $passed);

        return $passed;
    }

    /**
     * @param  list<Tool>|null  $tools
     */
    private function step(bool $isFinalStep, ?array $tools = null): PendingStep
    {
        return new PendingStep(
            number: $isFinalStep ? 4 : 1,
            isFinalStep: $isFinalStep,
            provider: 'anthropic',
            model: 'claude-sonnet-5-5',
            instructions: self::Instructions,
            messages: [new UserMessage('How much did I pay for my last trip?')],
            tools: $tools ?? [$this->tool()],
            schema: null,
            options: null,
        );
    }

    private function tool(): Tool
    {
        return new class implements Tool
        {
            public function description(): string
            {
                return 'Reads nothing.';
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }

            public function handle(Request $request): string
            {
                return '';
            }
        };
    }
}
