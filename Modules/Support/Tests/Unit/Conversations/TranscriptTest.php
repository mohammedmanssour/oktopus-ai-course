<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Support\Conversations\Transcript;
use Modules\Support\Data\UserStateData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The rows have the form that the store of the SDK writes (StoredRowFormTest holds it).
 */
class TranscriptTest extends TestCase
{
    use MakesHelpArticles,
        RefreshDatabase;

    #[Test]
    public function the_question_is_the_text_of_the_user_with_no_task_line_and_no_tag(): void
    {
        $prompt = QuestionPrompt::for('Why is my final fare higher than the estimate?', CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Dubai'), new UserStateData([Role::Rider]));

        [$message] = Transcript::messages([$this->row('user', $prompt)], Channel::UserApp);

        $this->assertSame('user', $message['role']);
        $this->assertSame([['type' => 'text', 'text' => 'Why is my final fare higher than the estimate?']], $message['parts']);
    }

    #[Test]
    public function an_answer_has_the_parts_of_each_step_in_the_sequence_of_the_stream_with_each_tool_call_and_its_result(): void
    {
        [$message] = Transcript::messages([$this->row('assistant', 'Your last trip was trip 285.', steps: [
            $this->step(toolCalls: [['id' => 'call-1', 'name' => 'ListTrips', 'arguments' => ['limit' => 1], 'result' => 'Trips 1 to 1 of 45.']]),
            $this->step('Your last trip was trip 285.'),
        ])], Channel::UserApp);

        $this->assertSame([
            ['type' => 'step-start'],
            ['type' => 'tool-ListTrips', 'toolCallId' => 'call-1', 'state' => 'output-available', 'input' => ['limit' => 1], 'output' => 'Trips 1 to 1 of 45.'],
            ['type' => 'step-start'],
            ['type' => 'text', 'text' => 'Your last trip was trip 285.', 'state' => 'done'],
        ], $message['parts']);
        $this->assertSame('completed', $message['metadata']['status']);
        $this->assertSame([], $message['metadata']['sources']);
    }

    /**
     * The stored answer has the source lines that the model wrote (ADR 0035). The user reads the text without them,
     * and the sources that the reader can open.
     */
    #[Test]
    public function an_answer_has_no_source_line_in_its_text_and_has_the_sources_that_the_reader_can_open(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Admin)->create(['slug' => 'unpaid-trip-policy']);

        $messages = Transcript::messages([
            $this->question('How do I pay it?', ['pay-an-unpaid-trip']),
            $this->row('assistant', '', steps: [$this->step("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: unpaid-trip-policy]")]),
            $this->question('And then?', ['pay-an-unpaid-trip']),
            $this->row('assistant', '', steps: [$this->step('[SOURCE: pay-an-unpaid-trip]')]),
        ], Channel::UserApp);

        $this->assertSame('How do I pay it?', $messages[0]['parts'][0]['text']);
        $source = ['type' => 'source-document', 'sourceId' => 'pay-an-unpaid-trip', 'mediaType' => 'text/markdown', 'title' => 'Settle an unpaid trip'];
        $this->assertSame([['type' => 'step-start'], ['type' => 'text', 'text' => 'Open the trip, and tap Pay.', 'state' => 'done'], $source], $messages[1]['parts']);
        $this->assertSame([['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'section' => null]], $messages[1]['metadata']['sources']);
        $this->assertFalse($messages[1]['metadata']['noAnswer']);
        $this->assertSame([['type' => 'step-start'], $source], $messages[3]['parts']);
    }

    /**
     * The stored prompt of a turn is the record of what the model got (ADR 0028). The transcript shows a source only
     * when the block of that prompt has the article (ADR 0041): the article of a different turn is not a source.
     */
    #[Test]
    public function a_source_is_shown_only_when_the_stored_prompt_of_its_turn_has_the_article(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods', 'title' => 'Add a card']);

        $messages = Transcript::messages([
            $this->question('How do I pay it?', ['pay-an-unpaid-trip']),
            $this->row('assistant', '', steps: [$this->step("Tap Pay.\n[SOURCE: pay-an-unpaid-trip]")]),
            $this->question('Which cards?', ['payment-methods']),
            $this->row('assistant', '', steps: [$this->step("Each card.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]")]),
            $this->question('Thanks', []),
            $this->row('assistant', '', steps: [$this->step("You are welcome.\n[SOURCE: payment-methods]")]),
        ], Channel::UserApp);

        $this->assertSame(['pay-an-unpaid-trip'], array_column($messages[1]['metadata']['sources'], 'slug'));
        $this->assertSame(['payment-methods'], array_column($messages[3]['metadata']['sources'], 'slug'));
        $this->assertSame([], $messages[5]['metadata']['sources']);
    }

    /**
     * A source can come from a search of the model (FindHelpArticles, ADR 0042). The stored steps of the answer have
     * the result of each search, so the transcript shows the source again. A result of a different tool that holds a
     * block gives no article.
     */
    #[Test]
    public function a_source_from_a_search_result_of_the_turn_is_shown_and_a_source_from_neither_place_is_not(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'when-the-driver-cancels', 'title' => 'When your driver cancels the trip']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods', 'title' => 'Add a card']);
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'cancel-a-trip', 'title' => 'Cancel a trip']);
        $found = fn (string $slug): string => (string) HelpArticlesBlock::for($this->retrieved([$slug => 'A part of the article.']));

        $messages = Transcript::messages([
            $this->question('What happened to my last trip?', ['payment-methods']),
            $this->row('assistant', '', steps: [
                $this->step(toolCalls: [
                    ['id' => 'call-1', 'name' => 'LookupTrip', 'arguments' => ['trip_id' => 280], 'result' => $found('cancel-a-trip')],
                    ['id' => 'call-2', 'name' => 'FindHelpArticles', 'arguments' => ['query' => 'My driver cancelled the trip. Do I pay?'], 'result' => $found('when-the-driver-cancels')],
                ]),
                $this->step("It costs you nothing.\n[SOURCE: when-the-driver-cancels]\n[SOURCE: cancel-a-trip]"),
            ]),
        ], Channel::UserApp);

        $this->assertSame([['slug' => 'when-the-driver-cancels', 'title' => 'When your driver cancels the trip', 'section' => null]], $messages[1]['metadata']['sources']);
    }

    #[Test]
    public function an_answer_with_no_question_before_it_shows_no_source(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip']);

        [$message] = Transcript::messages([$this->row('assistant', '', steps: [$this->step("Tap Pay.\n[SOURCE: pay-an-unpaid-trip]")])], Channel::UserApp);

        $this->assertSame([], $message['metadata']['sources']);
    }

    /**
     * A stored refusal has its marker, as the model wrote it. The transcript removes it, sets the flag, and shows no
     * source, also when the stored answer names an article of its turn.
     */
    #[Test]
    public function a_refusal_has_the_flag_no_marker_in_its_text_and_no_source(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'payment-methods']);

        $messages = Transcript::messages([
            $this->question('How do I give my driver a tip?', ['payment-methods']),
            $this->row('assistant', '', steps: [$this->step("I do not have information about tips.\n[SOURCE: payment-methods]\n[NO_ANSWER]")]),
        ], Channel::UserApp);

        $this->assertSame([['type' => 'step-start'], ['type' => 'text', 'text' => 'I do not have information about tips.', 'state' => 'done']], $messages[1]['parts']);
        $this->assertTrue($messages[1]['metadata']['noAnswer']);
        $this->assertSame([], $messages[1]['metadata']['sources']);
    }

    /**
     * An answer that was stored before the marker existed has no marker. It reads as an answer.
     */
    #[Test]
    public function a_stored_answer_with_no_marker_is_not_a_refusal(): void
    {
        $messages = Transcript::messages([
            $this->question('How do I give my driver a tip?', []),
            $this->row('assistant', '', steps: [$this->step('I do not have information about tips.')]),
        ], Channel::UserApp);

        $this->assertFalse($messages[1]['metadata']['noAnswer']);
    }

    #[Test]
    public function the_sources_of_a_page_are_read_with_one_query(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip']);
        $rows = [];

        foreach (range(1, 5) as $turn) {
            $rows[] = $this->question("Question {$turn}", ['pay-an-unpaid-trip']);
            $rows[] = $this->row('assistant', '', steps: [$this->step("Answer {$turn}.\n[SOURCE: pay-an-unpaid-trip]")]);
        }

        DB::enableQueryLog();
        $messages = Transcript::messages($rows, Channel::UserApp);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertCount(1, $messages[9]['metadata']['sources']);
    }

    #[Test]
    public function a_failed_turn_has_the_status_failed_its_steps_and_a_tool_call_with_no_result_as_an_error(): void
    {
        [$message] = Transcript::messages([$this->row('assistant', '', 'failed', [
            $this->step(toolCalls: [['id' => 'call-1', 'name' => 'LookupTrip', 'arguments' => ['trip_id' => 285]]]),
        ])], Channel::UserApp);

        $this->assertSame('failed', $message['metadata']['status']);
        $this->assertSame([
            ['type' => 'step-start'],
            ['type' => 'tool-LookupTrip', 'toolCallId' => 'call-1', 'state' => 'output-error', 'input' => ['trip_id' => 285], 'errorText' => Transcript::Interrupted],
        ], $message['parts']);
    }

    #[Test]
    public function a_paused_turn_has_the_tool_call_that_waits_for_an_approval_with_its_reason(): void
    {
        [$message] = Transcript::messages([$this->row('assistant', '', 'paused', [
            $this->step(toolCalls: [['id' => 'call-1', 'name' => 'RequestRefund', 'arguments' => ['trip_id' => 285], 'approval_reason' => 'A refund moves money.']]),
        ])], Channel::UserApp);

        $this->assertSame('paused', $message['metadata']['status']);
        $this->assertSame(
            ['type' => 'tool-RequestRefund', 'toolCallId' => 'call-1', 'state' => 'approval-requested', 'input' => ['trip_id' => 285], 'approval' => ['id' => 'call-1', 'reason' => 'A refund moves money.']],
            $message['parts'][1],
        );
    }

    /**
     * The stored row of a question: the prompt as the SDK stores it, with the block of its help articles.
     *
     * @param  list<string>  $slugs  the articles of the block
     * @return object{id: string, role: string, content: string, steps: string, status: string, created_at: string}
     */
    private function question(string $text, array $slugs): object
    {
        $articles = $this->retrieved(array_fill_keys($slugs, 'Open the trip in the app, and tap Pay.'));

        return $this->row('user', QuestionPrompt::for($text, CarbonImmutable::parse('2026-12-22 10:27:52', 'Asia/Dubai'), new UserStateData([Role::Rider]), articles: $articles));
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return object{id: string, role: string, content: string, steps: string, status: string, created_at: string}
     */
    private function row(string $role, string $content, string $status = 'completed', array $steps = []): object
    {
        return (object) [
            'id' => fake()->uuid(),
            'role' => $role,
            'content' => $content,
            'steps' => (string) json_encode($steps),
            'status' => $status,
            'created_at' => '2026-12-22 06:27:52',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $toolCalls
     * @return array<string, mixed>
     */
    private function step(string $content = '', array $toolCalls = []): array
    {
        return ['content' => $content, 'tool_calls' => $toolCalls, 'reasoning' => '', 'replay_blocks' => [], 'provider_tool_calls' => []];
    }
}
