<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A stored conversation has one entry: LoadConversation::find(), with the user and the app of the credential (ADR
 * 0027). The SDK continues any id that it gets, and its check conversationBelongsTo() has no caller. So the test
 * refuses every other common way to a stored conversation in the code of Oktopus:
 *
 * - A call of the methods of the trait RemembersConversations: only SupportAgent::continues() calls continue().
 * - A Conversation that a class builds itself: only StartConversation and LoadConversation build one.
 * - A read or a write of the stored rows: the model of the SDK, the two tables, and StoredConversation.
 * - A read with no user: only the classes of the background list call findForBackground().
 */
class StoredConversationsHaveOneEntryTest extends TestCase
{
    use ScansPhpFiles;

    /** The methods of RemembersConversations that continue or start a stored conversation. */
    private const array TraitMethods = ['continue', 'continueorstart', 'foruser', 'forparticipant', 'continuelastconversation'];

    /** The classes that can call the methods of the trait. */
    private const array CallTheTrait = ['Modules/Support/Agents/SupportAgent.php'];

    /** The classes that can build a Conversation. */
    private const array BuildAConversation = [
        'Modules/Support/Actions/StartConversation.php',
        'Modules/Support/Actions/LoadConversation.php',
    ];

    /** The classes that can read or write the stored rows. The migrations and the factories are also permitted. */
    private const array ReadTheRows = [
        'Modules/Support/Models/StoredConversation.php',
        'Modules/Support/Conversations/SupportConversationStore.php',
        'Modules/Support/Actions/StartConversation.php',
        'Modules/Support/Actions/LoadConversation.php',
        'Modules/Support/Actions/DeleteConversation.php',
        'Modules/Support/Console/PruneConversationsCommand.php',
    ];

    /** The classes with no request and no user, which read a conversation by its id only. */
    private const array ReadInTheBackground = ['Modules/Support/Jobs/SummarizeConversationJob.php'];

    #[Test]
    public function only_the_support_agent_calls_the_methods_of_the_trait(): void
    {
        $this->assertSame([], $this->violations($this->appCode(), 'trait', self::CallTheTrait), 'Continue a conversation with SupportAgent::continues() and a Conversation from LoadConversation.');
    }

    #[Test]
    public function only_start_conversation_and_load_conversation_build_a_conversation(): void
    {
        $this->assertSame([], $this->violations($this->appCode(), 'build', self::BuildAConversation), 'Get a Conversation from StartConversation or LoadConversation.');
    }

    #[Test]
    public function only_the_listed_classes_read_or_write_the_stored_rows(): void
    {
        $this->assertSame([], $this->violations($this->appCode(), 'rows', self::ReadTheRows), 'Read a stored conversation with LoadConversation::find(), with the user and the app of the credential.');
    }

    #[Test]
    public function only_the_background_list_reads_a_conversation_with_no_user(): void
    {
        $this->assertSame([], $this->violations($this->appCode(), 'background', self::ReadInTheBackground), 'A class with a request reads a conversation with LoadConversation::find(). Add a class with no user to the background list.');
    }

    #[Test]
    public function each_way_around_the_entry_is_caught(): void
    {
        $fixtures = dirname(__DIR__, 2).'/Fixtures/Architecture/Conversations';
        $fixture = 'tests/Fixtures/Architecture/Conversations/ReadsAConversationById.php';

        $this->assertSame(["{$fixture}:19 continue()"], $this->violations([$fixtures], 'trait', []));
        $this->assertSame(["{$fixture}:20 new Conversation()"], $this->violations([$fixtures], 'build', []));
        $this->assertSame(["{$fixture}:21 StoredConversation::query"], $this->violations([$fixtures], 'rows', []));
        $this->assertSame(["{$fixture}:22 findForBackground()"], $this->violations([$fixtures], 'background', []));
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return list<string>
     */
    private function appCode(): array
    {
        return [$this->root().'/app', $this->root().'/Modules'];
    }

    /**
     * @param  list<string>  $directories
     * @param  'trait'|'build'|'rows'|'background'  $rule
     * @param  list<string>  $permitted  the paths from the root of the project that the rule permits
     * @return list<string>
     */
    private function violations(array $directories, string $rule, array $permitted): array
    {
        $violations = [];

        foreach ($directories as $directory) {
            foreach ($this->phpFiles($directory) as $path) {
                $relative = ltrim(substr($path, strlen($this->root())), '/');

                if (in_array($relative, $permitted, true) || ($rule === 'rows' && str_contains($relative, '/database/'))) {
                    continue;
                }

                foreach ($this->matchesOf((string) file_get_contents($path), $rule) as [$line, $text]) {
                    $violations[] = "{$relative}:{$line} {$text}";
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<array{int, string}> the line and the text of each match of the rule
     */
    private function matchesOf(string $code, string $rule): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn (\PhpToken $token): bool => ! $token->isIgnorable()));
        $matches = [];

        foreach ($tokens as $index => $token) {
            $before = $tokens[$index - 1] ?? null;
            $after = $tokens[$index + 1] ?? null;
            $isCalled = $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) && $after?->text === '(';

            $match = match ($rule) {
                'trait' => $token->is(T_STRING) && $isCalled && in_array(strtolower($token->text), self::TraitMethods, true)
                    ? "{$token->text}()" : null,
                'build' => $token->is(T_NEW) && in_array($after?->text, ['Conversation', '\\Modules\\Support\\Conversations\\Conversation'], true)
                    ? 'new Conversation()' : null,
                'rows' => $this->namesTheRows($token, $after, $tokens[$index + 2] ?? null),
                'background' => $token->is(T_STRING) && $isCalled && $token->text === 'findForBackground'
                    ? 'findForBackground()' : null,
            };

            if ($match !== null) {
                $matches[] = [$token->line, $match];
            }
        }

        return $matches;
    }

    /**
     * A static call on StoredConversation, a name of the models of the SDK, or the name of one of the two tables.
     */
    private function namesTheRows(\PhpToken $token, ?\PhpToken $after, ?\PhpToken $member): ?string
    {
        if ($token->is(T_STRING) && $token->text === 'StoredConversation' && $after?->is(T_DOUBLE_COLON) && $member !== null && strtolower($member->text) !== 'class') {
            return "StoredConversation::{$member->text}";
        }

        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && in_array(ltrim($token->text, '\\'), ['ConversationMessage', 'Laravel\\Ai\\Models\\Conversation', 'Laravel\\Ai\\Models\\ConversationMessage'], true)) {
            return ltrim($token->text, '\\');
        }

        if ($token->is(T_CONSTANT_ENCAPSED_STRING) && str_contains($token->text, 'agent_conversation')) {
            return $token->text;
        }

        return null;
    }
}
