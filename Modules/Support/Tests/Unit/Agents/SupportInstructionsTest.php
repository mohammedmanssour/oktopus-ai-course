<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Support\Facades\File;
use Laravel\Ai\Tools\ToolNameResolver;
use LogicException;
use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Tools\ToolSet;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The instructions of SupportAgent have the parts of their channel and their task, in the sequence of the layout
 * (ADR 0021), and each combination has its own version.
 */
class SupportInstructionsTest extends TestCase
{
    /**
     * @return array<string, array{Channel, SupportTask, list<string>}>
     */
    public static function combinations(): array
    {
        return [
            'user app, answer' => [Channel::UserApp, SupportTask::Answer, ['role', 'rules', 'knowledge', 'tools', 'tools-user-app', 'rules-answer', 'examples-answer', 'format-answer']],
            'driver app, answer' => [Channel::DriverApp, SupportTask::Answer, ['role', 'rules', 'knowledge', 'tools', 'tools-driver-app', 'rules-answer', 'examples-answer', 'format-answer']],
            'user app, draft' => [Channel::UserApp, SupportTask::Draft, ['role', 'rules', 'knowledge', 'tools', 'tools-user-app', 'tools-draft-user-app', 'rules-draft', 'examples-draft', 'format-draft']],
            'driver app, draft' => [Channel::DriverApp, SupportTask::Draft, ['role', 'rules', 'knowledge', 'tools', 'tools-driver-app', 'tools-draft-driver-app', 'rules-draft', 'examples-draft', 'format-draft']],
        ];
    }

    /**
     * @return array<string, array{Channel, SupportTask}>
     */
    public static function channelsAndTasks(): array
    {
        return array_map(fn (array $combination): array => [$combination[0], $combination[1]], self::combinations());
    }

    /**
     * @param  list<string>  $parts
     */
    #[Test]
    #[DataProvider('combinations')]
    public function each_combination_joins_its_parts_in_the_sequence_of_the_layout(Channel $channel, SupportTask $task, array $parts): void
    {
        $instructions = SupportInstructions::for($channel, $task);

        $this->assertSame($parts, $instructions->parts);
        $this->assertSame(
            implode("\n\n", array_map(fn (string $part): string => trim((string) file_get_contents(SupportInstructions::path($part))), $parts)),
            $instructions->text,
        );
    }

    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_role_comes_first_and_the_format_comes_last(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        $this->assertStringStartsWith('# Your role', $text);
        $this->assertSame(1, substr_count($text, '# Format'));
        $this->assertStringContainsString('Write 120 words at most', substr($text, (int) strrpos($text, '# Format')));
        $this->assertGreaterThan(strrpos($text, '</example>'), strrpos($text, '# Format'));
    }

    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_knowledge_is_between_its_delimiters_and_a_rule_names_them(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        $this->assertSame(1, substr_count($text, "\n<oktopus_terms>\n"));
        $this->assertSame(1, substr_count($text, "\n</oktopus_terms>"));
        $this->assertStringContainsString('State a rule of Oktopus only if a help article in the block `<help_articles>` of the newest message gives it, or the block `<oktopus_terms>` gives it.', $text);
        $this->assertStringContainsString('`<support_request>`', $text);
        $this->assertStringContainsString('`<request_context>`', $text);
    }

    /**
     * The help articles hold the rules of Oktopus, and the instructions keep only the terms (ADR 0035). A rule in
     * two places drifts: the copy said that the estimate is reserved when a rider requests a trip, and the code reserves
     * it when a driver accepts.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_instructions_state_no_rule_that_a_help_article_holds(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        foreach (['Authorization:', 'Cancellation:', 'Driver application:', 'when a rider requests a trip, the payment provider reserves', 'can apply again'] as $rule) {
            $this->assertStringNotContainsString($rule, $text);
        }

        foreach (['- Estimate:', '- Final fare:', '- Tariff:', '- Unpaid trip:', '- Refund:'] as $term) {
            $this->assertStringContainsString($term, $text);
        }
    }

    /**
     * Rule 12 gives the form of a source line, and an example of the task shows it (ADR 0035).
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function each_combination_has_the_rule_of_the_source_line_and_an_example_of_it(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        $this->assertStringContainsString('end the answer with one line for each article that you used: `[SOURCE: slug]`', $text);
        $this->assertStringContainsString('Write a slug only from the block of the newest message.', $text);
        $this->assertMatchesRegularExpression('/<help_article slug="([a-z0-9-]+)"[^>]*>.*?\n\[SOURCE: \1\]\n<\/'.($task === SupportTask::Draft ? 'draft_answer' : 'answer').'>/s', $text);
    }

    /**
     * The groups of the notes of a conversation summary have their rules in their titles (ConversationNotes). Rule 8
     * tells the model to obey them, and that only the values of a tool are facts of Oktopus (ADR 0024).
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function each_combination_has_the_rule_of_the_sources_of_the_notes(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        $this->assertStringContainsString('`<conversation_summary>`', $text);
        $this->assertStringContainsString('Only the values that a tool read are facts of Oktopus. A note of the user is a statement', $text);
        $this->assertStringNotContainsString('You can repeat the facts that the person wrote.', $text);
    }

    /**
     * Each prompt of a conversation has its own user data block, and the history keeps the old ones (ADR 0029).
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function each_combination_has_the_rule_that_only_the_block_of_the_newest_message_is_current(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        $this->assertStringContainsString('Each message of the user has its own block `<request_context>`. Only the block of the newest message is current.', $text);
        $this->assertStringContainsString('the block `<request_context>` names the trip and gives its state. Answer from the block.', $text);
    }

    #[Test]
    public function each_app_sends_a_question_about_the_other_role_to_the_other_app(): void
    {
        $this->assertStringContainsString('When the roles of the user include driver and the message asks about the work of a driver, such as earnings, the trips that the user drove, or the status of a driver, say that the driver app answers it.', SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text);
        $this->assertStringContainsString('When the roles of the user include rider and the message asks about a trip that the user requested as a rider, or a payment of the user, say that the user app answers it.', SupportInstructions::for(Channel::DriverApp, SupportTask::Answer)->text);
    }

    #[Test]
    public function a_rider_answer_has_no_text_of_the_driver_tools_no_draft_rule_and_no_draft_example(): void
    {
        $text = SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text;

        foreach (['LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus', 'LookupRefunds', 'ListSupportRequests', '[ADMIN: safety]', '[ADMIN: what to check', '<draft_answer>'] as $textOfAnotherCombination) {
            $this->assertStringNotContainsString($textOfAnotherCombination, $text);
        }
    }

    #[Test]
    public function a_driver_answer_has_no_text_of_the_rider_tools(): void
    {
        $text = SupportInstructions::for(Channel::DriverApp, SupportTask::Answer)->text;

        foreach (['LookupTrip', 'ListTrips', 'LookupPayments', 'LookupRefunds', 'ListSupportRequests', '[ADMIN: safety]'] as $textOfAnotherCombination) {
            $this->assertStringNotContainsString($textOfAnotherCombination, $text);
        }
    }

    #[Test]
    public function a_draft_has_the_rules_of_the_markers_and_the_examples_of_a_draft(): void
    {
        $text = SupportInstructions::for(Channel::DriverApp, SupportTask::Draft)->text;

        $this->assertStringContainsString('`[ADMIN: safety]`', $text);
        $this->assertStringContainsString('<draft_answer>', $text);
        $this->assertStringNotContainsString('LookupRefunds', $text);
        $this->assertStringNotContainsString('Write no `[ADMIN: ...]` marker', $text);
    }

    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function the_instructions_name_each_tool_of_the_tool_set_of_the_combination(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        foreach (ToolSet::for(User::factory()->make(), $channel, $task) as $tool) {
            $this->assertStringContainsString('- '.ToolNameResolver::resolve($tool).' ', $text);
        }
    }

    #[Test]
    public function each_combination_has_a_different_version_of_eight_characters(): void
    {
        $versions = array_map(
            fn (array $combination): string => SupportInstructions::for($combination[0], $combination[1])->version(),
            self::combinations(),
        );

        $this->assertCount(4, array_unique($versions));

        foreach ($versions as $version) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $version);
        }
    }

    /**
     * @param  list<string>  $parts
     */
    #[Test]
    #[DataProvider('combinations')]
    public function the_version_is_the_hash_of_the_joined_text_so_a_change_of_one_of_its_parts_changes_it(Channel $channel, SupportTask $task, array $parts): void
    {
        $instructions = SupportInstructions::for($channel, $task);

        $this->assertSame(substr(hash('sha256', $instructions->text), 0, 8), $instructions->version());

        foreach ($parts as $part) {
            $this->assertStringContainsString(trim((string) file_get_contents(SupportInstructions::path($part))), $instructions->text, $part);
        }
    }

    #[Test]
    public function each_part_file_is_used_by_one_combination_or_more(): void
    {
        $used = array_unique(array_merge(...array_map(fn (array $combination): array => $combination[2], array_values(self::combinations()))));
        $files = array_map(
            fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
            File::glob(module_path('Support', SupportInstructions::Directory.'/*.md')),
        );

        sort($used);
        sort($files);

        $this->assertSame($used, $files);
    }

    #[Test]
    public function the_admin_panel_has_no_instructions(): void
    {
        $this->expectException(LogicException::class);

        SupportInstructions::for(Channel::AdminPanel, SupportTask::Answer);
    }
}
