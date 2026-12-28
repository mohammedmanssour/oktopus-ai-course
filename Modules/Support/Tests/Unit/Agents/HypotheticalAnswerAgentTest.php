<?php

namespace Modules\Support\Tests\Unit\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Enums\Lab;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class HypotheticalAnswerAgentTest extends TestCase
{
    #[Test]
    public function the_instructions_come_from_the_file_and_forbid_an_amount(): void
    {
        $instructions = (new HypotheticalAnswerAgent)->instructions();

        $this->assertSame(trim((string) file_get_contents(module_path('Support', HypotheticalAnswerAgent::InstructionsPath))), $instructions);
        $this->assertStringContainsString('Do not write an amount', $instructions);
    }

    #[Test]
    public function the_request_has_a_short_timeout_a_small_output_limit_no_thinking_and_a_record_in_the_inspector(): void
    {
        $agent = new HypotheticalAnswerAgent;
        $class = new ReflectionClass($agent);

        $this->assertSame(5, $class->getAttributes(Timeout::class)[0]->newInstance()->value);
        $this->assertSame(200, $class->getAttributes(MaxTokens::class)[0]->newInstance()->value);
        $this->assertSame(['thinking' => ['type' => 'disabled']], $agent->providerOptions(Lab::Anthropic));
        $this->assertSame([], $agent->providerOptions(Lab::OpenAI));
        $this->assertEquals([new InspectContext(HypotheticalAnswerAgent::class)], $agent->middleware());
    }
}
