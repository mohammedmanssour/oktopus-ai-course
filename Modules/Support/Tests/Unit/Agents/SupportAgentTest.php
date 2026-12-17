<?php

namespace Modules\Support\Tests\Unit\Agents;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Attributes\WithoutBroadcasting;
use Laravel\Ai\Streaming\Events\ToolResult;
use Modules\Ai\Middleware\AnswerOnTheLastStep;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Prompts\UserText;
use Modules\Support\Tools\ListTrips;
use Modules\Support\Tools\LookupPayments;
use Modules\Support\Tools\LookupTrip;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class SupportAgentTest extends TestCase
{
    #[Test]
    public function its_instructions_come_from_the_file_of_the_module(): void
    {
        $instructions = (new SupportAgent)->instructions();

        $this->assertNotSame('', $instructions);
        $this->assertSame(trim((string) file_get_contents(module_path('Support', SupportAgent::InstructionsPath))), $instructions);
    }

    #[Test]
    public function its_instructions_name_the_tags_that_the_prompt_uses(): void
    {
        $instructions = (new SupportAgent)->instructions();

        $this->assertStringContainsString(UserText::OpeningTag, $instructions);
        $this->assertStringContainsString(UserText::ClosingTag, $instructions);
    }

    #[Test]
    public function its_instructions_name_each_of_its_tools(): void
    {
        $instructions = (new SupportAgent)->instructions();

        foreach ((new SupportAgent(User::factory()->make()))->tools() as $tool) {
            $this->assertStringContainsString(class_basename($tool), $instructions);
        }
    }

    #[Test]
    public function the_version_of_its_instructions_is_eight_characters_of_their_hash(): void
    {
        $agent = new SupportAgent;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $agent->instructionsVersion());
        $this->assertSame(substr(hash('sha256', $agent->instructions()), 0, 8), $agent->instructionsVersion());
    }

    #[Test]
    public function a_broadcast_of_its_run_does_not_have_the_results_of_the_tools(): void
    {
        $this->assertSame([ToolResult::class], WithoutBroadcasting::eventsFor(new SupportAgent));
    }

    #[Test]
    public function it_counts_tokens_for_nobody_until_an_action_names_a_user(): void
    {
        $user = User::factory()->make();
        $tokenUser = User::factory()->make();

        $this->assertNull((new SupportAgent($user))->tokenUser());
        $this->assertSame($tokenUser, (new SupportAgent($user))->countsTokensFor($tokenUser)->tokenUser());
    }

    #[Test]
    public function with_a_user_it_has_the_tools_that_read_the_trips_and_the_payments_of_that_user(): void
    {
        $tools = [...(new SupportAgent(User::factory()->make()))->tools()];

        $this->assertCount(3, $tools);
        $this->assertInstanceOf(LookupTrip::class, $tools[0]);
        $this->assertInstanceOf(ListTrips::class, $tools[1]);
        $this->assertInstanceOf(LookupPayments::class, $tools[2]);
    }

    #[Test]
    public function the_description_of_each_tool_names_the_other_tools(): void
    {
        $tools = [...(new SupportAgent(User::factory()->make()))->tools()];
        $names = array_map(class_basename(...), $tools);

        foreach ($tools as $tool) {
            foreach (array_diff($names, [class_basename($tool)]) as $other) {
                $this->assertStringContainsString($other, $tool->description(), class_basename($tool).' does not name '.$other);
            }
        }
    }

    #[Test]
    public function its_step_limit_is_five_steps(): void
    {
        $attributes = (new ReflectionClass(SupportAgent::class))->getAttributes(MaxSteps::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(5, SupportAgent::MaxSteps);
        $this->assertSame(SupportAgent::MaxSteps, $attributes[0]->newInstance()->value);
    }

    #[Test]
    public function it_repairs_a_tool_call_with_a_name_that_no_tool_has(): void
    {
        $this->assertTrue(RepairToolCalls::isAppliedTo(new SupportAgent));
    }

    #[Test]
    public function on_the_last_step_it_answers_and_calls_no_tool(): void
    {
        $middleware = (new SupportAgent)->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(AnswerOnTheLastStep::class, $middleware[0]);
    }

    #[Test]
    public function without_a_user_it_has_no_tool(): void
    {
        $this->assertSame([], [...(new SupportAgent)->tools()]);
    }
}
