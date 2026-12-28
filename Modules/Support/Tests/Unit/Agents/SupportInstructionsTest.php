<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Support\Facades\File;
use Laravel\Ai\Tools\ToolNameResolver;
use LogicException;
use Modules\Support\Agents\SupportInstructions;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Evals\RetrievalEval;
use Modules\Support\Tools\ToolSet;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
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
            'user app, answer' => [Channel::UserApp, SupportTask::Answer, ['role', 'rules', 'knowledge', 'tools', 'tools-articles-block-and-tool', 'tools-user-app', 'rules-answer', 'examples-answer', 'format-answer']],
            'driver app, answer' => [Channel::DriverApp, SupportTask::Answer, ['role', 'rules', 'knowledge', 'tools', 'tools-articles-block-and-tool', 'tools-driver-app', 'rules-answer', 'examples-answer', 'format-answer']],
            'user app, draft' => [Channel::UserApp, SupportTask::Draft, ['role', 'rules', 'knowledge', 'tools', 'tools-articles-block-and-tool', 'tools-user-app', 'tools-draft-user-app', 'rules-draft', 'examples-draft', 'format-draft']],
            'driver app, draft' => [Channel::DriverApp, SupportTask::Draft, ['role', 'rules', 'knowledge', 'tools', 'tools-articles-block-and-tool', 'tools-driver-app', 'tools-draft-driver-app', 'rules-draft', 'examples-draft', 'format-draft']],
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
        $this->assertStringContainsString('State a rule of Oktopus only if a help article in a block `<help_articles>` of the newest message gives it, or the block `<oktopus_terms>` gives it.', $text);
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

        $this->assertStringContainsString('end the answer with one line for each article that gives it: `[SOURCE: slug]`', $text);
        $this->assertStringContainsString('Write a slug only from a block of the newest message: the block that the message holds, or the result of a search that you made for it.', $text);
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

    /**
     * The search tool is in each tool set of a user, so each combination has its lines (ADR 0042): when to search,
     * when not, and how to write the query. The lines name no tool of one app, because the two apps get them.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function each_combination_has_the_lines_of_the_search_tool(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;
        $part = trim((string) file_get_contents(SupportInstructions::path('tools-articles-block-and-tool')));

        $this->assertStringContainsString($part, $text);
        $this->assertStringContainsString('Call FindHelpArticles when a tool result gave you the subject of the message, and the block does not give the rule for that subject.', $part);
        $this->assertStringContainsString('When the block answers only one of them, search for the other one before you answer, with a query about that question only.', $part);
        $this->assertStringContainsString('When the block gives the rule that the message asks for, answer from it and do not search.', $part);
        $this->assertStringContainsString('Write no id, no name, no date, and no amount in the query.', $part);
        $this->assertStringContainsString('A result of a search that you made for the newest message is a block of the same form.', $text);
        $this->assertStringContainsString('A line "Help articles of that turn:" or "Help articles of that search:" in an earlier message', $text);

        foreach (['LookupTrip', 'ListTrips', 'LookupPayments', 'LookupDrivenTrip', 'ListDrivenTrips', 'LookupDriverStatus'] as $tool) {
            $this->assertStringNotContainsString($tool, $part);
        }
    }

    /**
     * Instructions that name a tool that the model does not have make the model call it. So the mode `block` removes the
     * lines of the tool too, and the version of each combination changes.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function with_the_mode_block_no_combination_has_the_lines_of_the_search_tool_and_the_version_changes(Channel $channel, SupportTask $task): void
    {
        $with = SupportInstructions::for($channel, $task);

        config(['support.articles.mode' => 'block']);
        $without = SupportInstructions::for($channel, $task);

        $this->assertSame([], preg_grep('/^tools-articles/', $without->parts));
        $this->assertStringNotContainsString('- FindHelpArticles ', $without->text);
        $this->assertNotSame($with->version(), $without->version());

        foreach (ToolSet::for(User::factory()->make(), $channel, $task) as $tool) {
            $this->assertStringContainsString('- '.ToolNameResolver::resolve($tool).' ', $without->text);
        }
    }

    /**
     * With no block, a line that says "code already searched" tells the model that a search ran. The model then refuses
     * a question that an article answers. So the mode `tool` has its own lines, and none of the lines of a block.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function with_the_mode_tool_each_combination_says_that_code_did_not_search(Channel $channel, SupportTask $task): void
    {
        $with = SupportInstructions::for($channel, $task);

        config(['support.articles.mode' => 'tool', 'support.conversations.search_question.mode' => 'written']);
        $tool = SupportInstructions::for($channel, $task);

        $this->assertSame(array_map(fn (string $part): string => str_replace('block-and-tool', 'tool', $part), $with->parts), $tool->parts);
        $this->assertStringContainsString('Code did not search the help articles for the newest message', $tool->text);
        $this->assertStringContainsString('Write that you do not have a rule only after a search for it.', $tool->text);
        $this->assertStringNotContainsString('Code already searched', $tool->text);
        $this->assertNotSame($with->version(), $tool->version());
    }

    /**
     * A search that failed is not a question that the help articles do not answer. So its answer has no marker of a
     * refusal, and the log of the refusals does not count it.
     */
    #[Test]
    public function a_direct_answer_after_a_failed_search_is_not_a_refusal(): void
    {
        $text = SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text;

        $this->assertStringContainsString('An answer after a search of the help articles that failed is not a refusal: say that you cannot read the help articles now.', $text);
        $this->assertStringContainsString('When the result says that the search failed, do not search again.', $text);
    }

    #[Test]
    public function each_app_sends_a_question_about_the_other_role_to_the_other_app(): void
    {
        $this->assertStringContainsString('When the roles of the user include driver and the message asks about the work of a driver, such as earnings, the trips that the user drove, or the status of a driver, say that the driver app answers it.', SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text);
        $this->assertStringContainsString('When the roles of the user include rider and the message asks about a trip that the user requested as a rider, or a payment of the user, say that the user app answers it.', SupportInstructions::for(Channel::DriverApp, SupportTask::Answer)->text);
    }

    /**
     * The grounding rule is for each combination (ADR 0041): a near article does not answer, an article that does not
     * name a thing is not a rule about it, and a question about the data of the user is not a question about a rule.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function each_combination_has_the_rule_of_the_near_article(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        $this->assertStringContainsString('A near article can be about the subject of the message and not answer it.', $text);
        $this->assertStringContainsString('An article that does not name a thing does not say that Oktopus does not have it.', $text);
        $this->assertStringContainsString('A question about the trips, the payments, or the account of the person is not a question about a rule', $text);
        $this->assertStringContainsString('An article that you read and that does not answer the message is not a source.', $text);
    }

    /**
     * A refusal is a form of a direct answer only. A draft goes to an admin, who can know the rule: it gets a marker
     * for the admin, and never the marker of a refusal.
     */
    #[Test]
    #[DataProvider('channelsAndTasks')]
    public function only_a_direct_answer_has_the_form_and_the_example_of_a_refusal(Channel $channel, SupportTask $task): void
    {
        $text = SupportInstructions::for($channel, $task)->text;

        if ($task === SupportTask::Answer) {
            $this->assertStringContainsString('one sentence that says which information you do not have, and then the line `[NO_ANSWER]` as the last line', $text);
            $this->assertMatchesRegularExpression('/<answer>\n[^\n]+\n\[NO_ANSWER\]\n<\/answer>/', $text);
            $this->assertStringNotContainsString('[ADMIN: no help article gives this rule', $text);
        } else {
            $this->assertStringNotContainsString('[NO_ANSWER]', $text);
            $this->assertStringContainsString('`[ADMIN: no help article gives this rule: what the writer asks]`', $text);
        }
    }

    /**
     * An example that the model can copy must not be a question of an eval: the eval then measures the example.
     */
    #[Test]
    public function the_example_of_a_refusal_is_not_a_question_of_the_question_set(): void
    {
        $text = SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->text;

        $this->assertStringContainsString('Can I change the language of the app to French?', $text);

        foreach ((new RetrievalEval)->dataset()->cases as $case) {
            $this->assertStringNotContainsStringIgnoringCase('language', RetrievalEval::question($case), $case->id);
        }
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
        array_push($used, 'rules-search-question', 'tools-articles-tool');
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

    /**
     * With `own`, code searches with the words of the message, and rule 11 says it. The part changes that for a direct
     * answer only: a draft has no turn before it.
     */
    #[Test]
    #[TestWith(['joined'])]
    #[TestWith(['written'])]
    public function a_search_question_that_is_not_the_words_of_the_user_adds_its_rule_to_a_direct_answer_only(string $mode): void
    {
        $this->assertNotContains('rules-search-question', SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->parts);

        config(['support.conversations.search_question.mode' => $mode]);

        $this->assertSame(['role', 'rules', 'rules-search-question', 'knowledge'], array_slice(SupportInstructions::for(Channel::UserApp, SupportTask::Answer)->parts, 0, 4));
        $this->assertNotContains('rules-search-question', SupportInstructions::for(Channel::UserApp, SupportTask::Draft)->parts);
    }
}
