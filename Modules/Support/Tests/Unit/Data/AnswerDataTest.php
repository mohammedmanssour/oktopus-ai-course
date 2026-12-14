<?php

namespace Modules\Support\Tests\Unit\Data;

use Laravel\Ai\Responses\Data\FinishReason;
use Modules\Support\Data\AnswerData;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnswerDataTest extends TestCase
{
    use MakesAnswers;

    #[Test]
    public function a_complete_answer_keeps_its_text_its_model_and_its_usage(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse(inputTokens: 2664, outputTokens: 590));

        $this->assertSame(self::AnswerText, $answer->text);
        $this->assertSame('claude-sonnet-5-5', $answer->meta->model);
        $this->assertSame(2664, $answer->meta->input_tokens);
        $this->assertSame(590, $answer->meta->output_tokens);
        $this->assertTrue($answer->meta->is_complete);
    }

    #[Test]
    public function an_answer_that_reached_the_output_limit_is_not_complete_and_keeps_its_usage(): void
    {
        $answer = AnswerData::fromAgentResponse($this->agentResponse('The final fare uses the', FinishReason::Length, 2664, 2000));

        $this->assertSame('The final fare uses the', $answer->text);
        $this->assertFalse($answer->meta->is_complete);
        $this->assertSame(2000, $answer->meta->output_tokens);
    }
}
