<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Modules\Support\Prompts\QuestionPrompt;
use Modules\Trips\Models\Trip;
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

    #[Test]
    public function without_a_trip_it_says_that_the_user_attached_none(): void
    {
        $this->assertStringContainsString("\nThe user attached no trip.\n", QuestionPrompt::for('Why?'));
    }

    #[Test]
    public function with_a_trip_it_names_the_trip_and_the_tool_that_reads_it(): void
    {
        $trip = new Trip;
        $trip->id = 236;

        $this->assertStringContainsString("\nThe user asks about trip 236. Read it with the LookupTrip tool before you answer.\n", QuestionPrompt::for('Why?', $trip));
    }
}
