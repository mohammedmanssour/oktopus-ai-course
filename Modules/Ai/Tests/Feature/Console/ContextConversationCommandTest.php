<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\PendingCommand;
use Modules\Ai\Models\ContextStep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContextConversationCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string Conversation = '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77';

    private const string Format = '%4s  %5s  %10s  %8s  %6s  %6s  %7s  %7s  %7s  %-30s  %s';

    #[Test]
    public function it_prints_one_line_for_each_turn_with_the_tokens_the_share_of_the_history_its_compaction_and_the_largest_part(): void
    {
        Carbon::setTestNow('2026-12-20 08:20:10');
        $this->turn(1, '019b2f61-0000-7000-8000-000000000001', 4576, historyMessages: 0, historyToolResults: 0);
        $this->turn(2, '019b2f61-0000-7000-8000-000000000002', 9000, historyMessages: 2000, historyToolResults: 9800);
        ContextStep::query()->where('turn', 2)->update(['removed_characters' => 12480, 'summary_through_turn' => 1, 'cache_read_tokens' => 4572]);
        ContextStep::factory()->create([
            'conversation_id' => self::Conversation,
            'turn' => 2,
            'invocation_id' => '019b2f61-0000-7000-8000-000000000002',
            'step' => 2,
            'limited' => true,
            'cache_read_tokens' => 8996,
            'finish_reason' => 'stop',
            'input_tokens' => 9000,
            'output_tokens' => 100,
            'sizes' => ['instructions' => 9400, 'tool_definitions' => 2100, 'user_messages' => 300, 'tool_results' => [], 'history_messages' => 2000, 'history_tool_results' => 9800],
        ]);

        $this->command('ai:context:conversation', ['conversation' => self::Conversation])
            ->expectsOutputToContain('Conversation '.self::Conversation.': SupportAgent, user none, model claude-sonnet-5-5, 2026-12-20 08:20:10.')
            ->expectsOutputToContain('Turns: 2. Steps: 3. Input tokens: 22,576. Output tokens: 608.')
            ->expectsOutputToContain('Prompt cache: 13,568 input tokens read, 0 written. Cache rate: 60.1%.')
            ->expectsOutputToContain(sprintf(self::Format, 'Turn', 'Steps', 'First step', 'Input', 'Cached', 'Output', 'History', 'Removed', 'Summary', 'Largest part', 'Run'))
            ->expectsOutputToContain(sprintf(self::Format, '1', '1', '4,576', '4,576', '0.0%', '254', '0.0%', '0', '-', 'instructions (79.7%)', '019b2f61-0000-7000-8000-000000000001'))
            ->expectsOutputToContain(sprintf(self::Format, '2', '2*', '9,000', '18,000', '75.4%', '354', '50.0%', '12,480', '1-1', 'history: tool results (41.5%)', '019b2f61-0000-7000-8000-000000000002'))
            ->expectsOutputToContain('A * after the steps marks a turn that the context limit ended')
            ->expectsOutputToContain('Removed: the characters of the history that compaction removed from the first step.')
            ->assertSuccessful();
    }

    #[Test]
    public function an_unknown_conversation_and_an_id_that_is_not_a_uuid_are_errors(): void
    {
        $this->command('ai:context:conversation', ['conversation' => '019b2f61-0000-7000-8000-000000000009'])
            ->expectsOutputToContain('The context inspector has no conversation with the id 019b2f61-0000-7000-8000-000000000009.')
            ->assertFailed();

        $this->command('ai:context:conversation', ['conversation' => 'not-a-conversation'])
            ->expectsOutputToContain('The context inspector has no conversation with the id not-a-conversation.')
            ->assertFailed();
    }

    #[Test]
    public function a_run_with_no_conversation_is_not_in_a_conversation(): void
    {
        ContextStep::factory()->create();

        $this->command('ai:context:conversation', ['conversation' => '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f10'])->assertFailed();
    }

    private function turn(int $turn, string $invocationId, int $inputTokens, int $historyMessages, int $historyToolResults): void
    {
        ContextStep::factory()->create([
            'conversation_id' => self::Conversation,
            'turn' => $turn,
            'invocation_id' => $invocationId,
            'input_tokens' => $inputTokens,
            'sizes' => ['instructions' => 9400, 'tool_definitions' => 2100, 'user_messages' => 300, 'tool_results' => [], 'history_messages' => $historyMessages, 'history_tool_results' => $historyToolResults],
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters = []): PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
