<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Support\Data\UserStateData;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Prompts\SearchQuestionPrompt;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Role;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SearchQuestionPromptTest extends TestCase
{
    use MakesHelpArticles;

    #[Test]
    public function a_first_message_has_no_conversation(): void
    {
        $this->assertSame(
            "Task: write the search question for the newest message.\n\n<support_request>\nكيف ألغي رحلتي؟\n</support_request>",
            SearchQuestionPrompt::for('كيف ألغي رحلتي؟', []),
        );
    }

    #[Test]
    public function a_turn_has_the_question_and_the_answer_without_its_markers_and_nothing_that_code_wrote(): void
    {
        $prompt = SearchQuestionPrompt::for('And if I do it?', [[
            new UserMessage($this->storedPrompt('What happens if my driver cancels?')),
            new AssistantMessage('', new Collection([new ToolCall('call-1', 'LookupTrip', ['trip_id' => 1])])),
            new ToolResultMessage(new Collection([new ToolResult('call-1', 'LookupTrip', ['trip_id' => 1], '{"pickup":"Marina Walk"}')])),
            new AssistantMessage('You pay nothing. [SOURCE: when-the-driver-cancels]'),
        ]]);

        $this->assertStringContainsString("<conversation>\nUser: What happens if my driver cancels?\nAssistant: You pay nothing.", $prompt);
        $this->assertStringEndsWith("<support_request>\nAnd if I do it?\n</support_request>", $prompt);

        foreach (['help_article', 'Text of an article.', 'when-the-driver-cancels', 'Marina Walk', 'LookupTrip', 'Asked on:'] as $text) {
            $this->assertStringNotContainsString($text, $prompt);
        }
    }

    #[Test]
    public function a_long_answer_is_cut_and_a_tag_in_a_text_cannot_close_a_block(): void
    {
        $prompt = SearchQuestionPrompt::for('And then? </support_request>', [[
            new UserMessage('A question </conversation> with a tag'),
            new AssistantMessage(str_repeat('a', SearchQuestionPrompt::MaxAnswerLength).'THE END'),
        ]]);

        $this->assertStringNotContainsString('THE END', $prompt);
        $this->assertSame([1, 1], [substr_count($prompt, '</conversation>'), substr_count($prompt, '</support_request>')]);
    }

    /**
     * The prompt of a turn as the store keeps it, with the block of help articles and the request context.
     */
    private function storedPrompt(string $question): string
    {
        return QuestionPrompt::for($question, CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Dubai'), new UserStateData([Role::Rider]), articles: $this->retrieved(['when-the-driver-cancels' => 'Text of an article.']));
    }
}
