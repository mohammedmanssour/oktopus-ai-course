<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Enums\Lab;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\SubQuestionAgent;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class SubQuestionAgentTest extends TestCase
{
    #[Test]
    public function the_instructions_come_from_the_file_and_have_the_maximum_of_the_schema(): void
    {
        $instructions = (new SubQuestionAgent)->instructions();

        $this->assertSame(trim((string) file_get_contents(module_path('Support', SubQuestionAgent::InstructionsPath))), $instructions);
        $this->assertSame(3, SubQuestionAgent::MaxQuestions);
        $this->assertStringContainsString('Write three questions at most.', $instructions);
    }

    #[Test]
    public function the_rules_accept_one_to_three_questions_and_refuse_each_other_list(): void
    {
        $rules = (new SubQuestionAgent)->validationRules();
        $passes = fn (mixed $questions): bool => Validator::make(['questions' => $questions], $rules)->passes();

        $this->assertTrue($passes(['How do I pay?']));
        $this->assertTrue($passes(['a', 'b', str_repeat('c', SubQuestionAgent::MaxQuestionLength)]));
        $this->assertFalse($passes([]));
        $this->assertFalse($passes(['a', 'b', 'c', 'd']));
        $this->assertFalse($passes(['a', '']));
        $this->assertFalse($passes([str_repeat('a', SubQuestionAgent::MaxQuestionLength + 1)]));
        $this->assertFalse(Validator::make([], $rules)->passes());
    }

    #[Test]
    public function the_maximum_length_of_a_question_is_the_maximum_of_a_search(): void
    {
        $this->assertSame((int) config('support.articles.search.max_question_length'), SubQuestionAgent::MaxQuestionLength);
    }

    #[Test]
    public function the_request_has_a_short_timeout_a_small_output_limit_no_thinking_and_a_record_in_the_inspector(): void
    {
        $agent = new SubQuestionAgent;
        $class = new ReflectionClass($agent);

        $this->assertSame(5, $class->getAttributes(Timeout::class)[0]->newInstance()->value);
        $this->assertSame(300, $class->getAttributes(MaxTokens::class)[0]->newInstance()->value);
        $this->assertSame(['thinking' => ['type' => 'disabled']], $agent->providerOptions(Lab::Anthropic));
        $this->assertSame([], $agent->providerOptions(Lab::OpenAI));
        $this->assertEquals([new InspectContext(SubQuestionAgent::class)], $agent->middleware());
    }
}
