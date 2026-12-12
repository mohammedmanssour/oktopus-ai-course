<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Modules\Support\Prompts\QuestionPrompt;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class QuestionPromptTest extends TestCase
{
    #[Test]
    public function it_gives_the_task_of_a_direct_answer_and_then_the_question_as_a_block(): void
    {
        $prompt = QuestionPrompt::for('Why is my final fare higher than the estimate?');

        $this->assertStringStartsWith('Task: write a direct answer to the question below.', $prompt);
        $this->assertStringContainsString('No admin reads it first.', $prompt);
        $this->assertStringEndsWith("<support_request>\nWhy is my final fare higher than the estimate?\n</support_request>", $prompt);
    }
}
