<?php

namespace Modules\Ai\Tests\Unit\Middleware;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\ToolChoice;
use Laravel\Ai\Tools\Request;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Ai\Context\LimitedRuns;
use Modules\Ai\Context\StepInstruction;
use Modules\Ai\Middleware\InspectContext;
use Modules\Ai\Middleware\LimitContext;
use Modules\Ai\Models\ContextStep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LimitContextTest extends TestCase
{
    use RefreshDatabase;

    private const string Instructions = 'You are the support assistant of Oktopus.';

    private const string InvocationId = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10';

    #[Test]
    public function a_step_above_the_limit_gets_no_tool_and_the_instruction_to_answer_and_keeps_its_tool_definitions(): void
    {
        $pending = $this->step(resultCharacters: 4000);
        $this->assertGreaterThan(1000, ContextEstimate::tokens(ContextSizes::of($pending)));

        $step = $this->passedOn($pending, limit: 1000);

        $this->assertSame(ToolChoice::none, $step->options?->toolChoice?->mode);
        $this->assertSame(self::Instructions, $step->instructions);
        $this->assertInstanceOf(StepInstruction::class, $step->messages[array_key_last($step->messages)]);
        $this->assertSame("# Context limit\n\n".LimitContext::Instruction, $step->messages[array_key_last($step->messages)]->content);
        $this->assertCount(1, $step->tools);
    }

    #[Test]
    public function a_step_at_or_below_the_limit_passes_unchanged(): void
    {
        $pending = $this->step(resultCharacters: 4000);

        $this->assertSame($pending, $this->passedOn($pending, limit: ContextEstimate::tokens(ContextSizes::of($pending))));
        $this->assertFalse(app(LimitedRuns::class)->has(self::InvocationId));
    }

    #[Test]
    public function the_last_step_and_a_step_without_tools_pass_unchanged(): void
    {
        $last = $this->step(resultCharacters: 4000, isFinalStep: true);
        $withoutTools = $this->step(resultCharacters: 4000, tools: []);

        $this->assertSame($last, $this->passedOn($last, limit: 1000));
        $this->assertSame($withoutTools, $this->passedOn($withoutTools, limit: 1000));
    }

    #[Test]
    public function a_limited_step_is_recorded_for_its_run_and_its_number(): void
    {
        $this->passedOn($this->step(resultCharacters: 4000, number: 2), limit: 1000);

        $runs = app(LimitedRuns::class);
        $this->assertTrue($runs->has(self::InvocationId));
        $this->assertTrue($runs->hasStep(self::InvocationId, 2));
        $this->assertFalse($runs->hasStep(self::InvocationId, 1));
        $this->assertFalse($runs->has('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f11'));
        $this->assertFalse($runs->has(null));
    }

    #[Test]
    public function the_context_inspector_after_it_marks_the_row_of_the_limited_step(): void
    {
        config(['inspector.enabled' => true]);
        $response = new StepResponse('You paid 46.07 AED.', [], FinishReason::Stop, new TextUsage(3100, 40), new Meta('anthropic', 'claude-sonnet-5-5'));
        $inspector = new InspectContext('Modules\Support\Agents\SupportAgent');
        $run = fn (PendingStep $step): StepResult => $inspector->handle($step, fn (): StepResult => new StepResult($response));

        (new LimitContext(1000))->handle($this->step(resultCharacters: 100, number: 0), $run)->response();
        (new LimitContext(1000))->handle($this->step(resultCharacters: 4000, number: 1), $run)->response();

        $this->assertSame([false, true], ContextStep::query()->orderBy('step')->pluck('limited')->all());
    }

    #[Test]
    public function the_instruction_says_that_no_tool_can_be_called_and_asks_for_what_could_not_be_checked(): void
    {
        $this->assertStringContainsString('you cannot call a tool', LimitContext::Instruction);
        $this->assertStringContainsString('what you could not check', LimitContext::Instruction);
    }

    /**
     * The step that the middleware gives to the next layer.
     */
    private function passedOn(PendingStep $pending, int $limit): PendingStep
    {
        $passed = null;

        (new LimitContext($limit))->handle($pending, function (PendingStep $step) use (&$passed): StepResult {
            $passed = $step;

            return StepResult::stop();
        });

        $this->assertInstanceOf(PendingStep::class, $passed);

        return $passed;
    }

    /**
     * A step after one tool result of the given size.
     *
     * @param  ?list<Tool>  $tools
     */
    private function step(int $resultCharacters, bool $isFinalStep = false, ?array $tools = null, int $number = 1): PendingStep
    {
        return new PendingStep(
            number: $number,
            isFinalStep: $isFinalStep,
            provider: 'anthropic',
            model: 'claude-sonnet-5-5',
            instructions: self::Instructions,
            messages: [
                new UserMessage('How much did I pay?'),
                new ToolResultMessage(new Collection([new ToolResult('call-1', 'ListTrips', [], str_repeat('a', $resultCharacters))])),
            ],
            tools: $tools ?? [new ListTripsTool],
            schema: null,
            options: null,
            invocationId: self::InvocationId,
        );
    }
}

/**
 * A tool without arguments, for a step that has a tool.
 */
final class ListTripsTool implements Tool
{
    public function description(): string
    {
        return 'Lists the trips of the user.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        return '';
    }
}
