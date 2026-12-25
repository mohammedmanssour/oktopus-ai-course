<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Enums\Lab;
use Modules\Ai\Middleware\InspectContext;
use Modules\Support\Agents\SearchQuestionAgent;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class SearchQuestionAgentTest extends TestCase
{
    #[Test]
    public function the_instructions_come_from_the_file(): void
    {
        $this->assertSame(trim((string) file_get_contents(module_path('Support', SearchQuestionAgent::InstructionsPath))), (new SearchQuestionAgent)->instructions());
    }

    #[Test]
    public function the_rules_accept_a_question_of_the_maximum_length_and_refuse_a_result_that_is_not_complete(): void
    {
        $rules = (new SearchQuestionAgent)->validationRules();
        $longest = str_repeat('a', SearchQuestionAgent::MaxQuestionLength);

        $this->assertTrue(Validator::make(['question' => $longest, 'needs_help_articles' => false], $rules)->passes());
        $this->assertFalse(Validator::make(['question' => $longest.'a', 'needs_help_articles' => true], $rules)->passes());
        $this->assertFalse(Validator::make(['question' => '', 'needs_help_articles' => true], $rules)->passes());
        $this->assertFalse(Validator::make(['question' => 'How do I pay?'], $rules)->passes());
    }

    /**
     * A search refuses a question above its maximum, so a longer written question would give no articles.
     */
    #[Test]
    public function the_maximum_length_of_a_question_is_the_maximum_of_a_search(): void
    {
        $this->assertSame((int) config('support.articles.search.max_question_length'), SearchQuestionAgent::MaxQuestionLength);
    }

    /**
     * The user waits for the request, and the tokens of the thinking count in the output limit: with the thinking on, a
     * message in Arabic used the full limit and the result was cut.
     */
    #[Test]
    public function the_request_has_a_short_timeout_a_small_output_limit_and_no_thinking(): void
    {
        $agent = new SearchQuestionAgent;
        $class = new ReflectionClass($agent);

        $this->assertSame(5, $class->getAttributes(Timeout::class)[0]->newInstance()->value);
        $this->assertSame(200, $class->getAttributes(MaxTokens::class)[0]->newInstance()->value);
        $this->assertSame(['thinking' => ['type' => 'disabled']], $agent->providerOptions(Lab::Anthropic));
        $this->assertSame([], $agent->providerOptions(Lab::OpenAI));
    }

    #[Test]
    public function the_context_inspector_records_each_step(): void
    {
        $this->assertEquals([new InspectContext(SearchQuestionAgent::class)], (new SearchQuestionAgent)->middleware());
    }
}
