<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Support\Conversations\Transcript;
use Modules\Support\Data\UserStateData;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The rows have the form that the store of the SDK writes (StoredRowFormTest holds it).
 */
class TranscriptTest extends TestCase
{
    use RefreshDatabase;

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
            $this->row('assistant', '', steps: [$this->step("Open the trip, and tap Pay.\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: unpaid-trip-policy]")]),
            $this->row('assistant', '', steps: [$this->step('[SOURCE: pay-an-unpaid-trip]')]),
        ], Channel::UserApp);

        $this->assertSame([['type' => 'step-start'], ['type' => 'text', 'text' => 'Open the trip, and tap Pay.', 'state' => 'done']], $messages[0]['parts']);
        $this->assertSame([['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip']], $messages[0]['metadata']['sources']);
        $this->assertSame([['type' => 'step-start']], $messages[1]['parts']);
    }

    #[Test]
    public function the_sources_of_a_page_are_read_with_one_query(): void
    {
        HelpArticle::factory()->forAudience(HelpArticleAudience::Rider)->create(['slug' => 'pay-an-unpaid-trip']);
        $rows = array_map(fn (int $turn): object => $this->row('assistant', '', steps: [$this->step("Answer {$turn}.\n[SOURCE: pay-an-unpaid-trip]")]), range(1, 5));

        DB::enableQueryLog();
        Transcript::messages($rows, Channel::UserApp);

        $this->assertCount(1, DB::getQueryLog());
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
