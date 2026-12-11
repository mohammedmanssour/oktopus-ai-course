<?php

namespace Modules\Support\Tests\Unit\Agents;

use Modules\Support\Agents\SupportAgent;
use Modules\Support\Prompts\SupportRequestPrompt;
use PHPUnit\Framework\Attributes\Test;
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

        $this->assertStringContainsString(SupportRequestPrompt::OpeningTag, $instructions);
        $this->assertStringContainsString(SupportRequestPrompt::ClosingTag, $instructions);
    }

    #[Test]
    public function the_version_of_its_instructions_is_eight_characters_of_their_hash(): void
    {
        $agent = new SupportAgent;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $agent->instructionsVersion());
        $this->assertSame(substr(hash('sha256', $agent->instructions()), 0, 8), $agent->instructionsVersion());
    }
}
