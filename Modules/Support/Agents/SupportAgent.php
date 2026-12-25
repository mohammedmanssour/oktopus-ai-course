<?php

namespace Modules\Support\Agents;

use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\RepairToolCalls;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Attributes\WithoutBroadcasting;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Laravel\Ai\Providers\Tools\ToolSearch;
use Laravel\Ai\Streaming\Events\ToolResult;
use Modules\Ai\Middleware\AnswerOnTheLastStep;
use Modules\Ai\Middleware\CompactConversation;
use Modules\Ai\Middleware\InspectContext;
use Modules\Ai\Middleware\LimitContext;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Enums\SupportTask;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Support\Tools\FindHelpArticles;
use Modules\Support\Tools\ToolSet;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Answers a rider or a driver who asks for help. It has its instructions, the prompt, and the tools that read
 * the data of one user: with a user, the tool set of the channel and the task; without one, it knows no trip and no
 * payment.
 *
 * The user, the channel, and the task come from the action that builds the agent. Each tool starts at that user
 * (ADR 0014), and ToolSet selects the tools from the channel and the task (ADR 0020). The model never selects the
 * user or the tools: it writes the arguments of a tool call, and an argument is not a credential. In the chat and
 * the questions route, the user and the channel come from the credential of the request. In the draft flow they are
 * the writer of the support request and its channel, not the admin who asked.
 *
 * The agent can search the help articles with the tool FindHelpArticles (ADR 0042). The action that builds the agent
 * gives it the chunks of the run (TurnChunks): the chunks of the block of the prompt. The tool adds the chunks of each
 * search and counts the searches, and the action reads the object after the run, for the check of each source. An
 * agent that gets no TurnChunks makes its own, with no block.
 *
 * The instructions are files, so a change of them is a change in version control with its own review. The channel
 * and the task select their parts, as they select the tools (SupportInstructions, ADR 0021): a rider who asks one
 * question does not read the tools of a driver or the rules of a draft. instructionsVersion() names the text that
 * wrote an answer, and each combination of a channel and a task has its own version.
 *
 * The user of the tools and the user of the budget are two questions. countsTokensFor() names the user whose daily
 * token budget pays for the run, and RecordStepTokenUsage counts each step for that user when the step ends. A run
 * that names nobody uses no budget: a draft answer (the admin has no budget, and the writer did not ask) and an
 * eval. So the action that builds the agent decides it, as it decides the user of the tools.
 *
 * A run can continue a stored conversation (continues(), ADR 0026). The SDK then sends the history of the
 * conversation before the prompt, in each step, and its middleware stores the turn after the run: the prompt in a
 * user row, and the steps with each tool call and result in an assistant row. The history comes from
 * LoadConversation, never from the client and never from the trait: messages() returns the history that the action
 * read, so the trait reads no row and its limit of 100 rows does not apply. continues() is the only way to a stored
 * conversation. Without a conversation, the model gets the instructions and the prompt, nothing from an earlier
 * run, and the SDK stores nothing. A conversation
 * has a context limit (ContextLimit, ADR 0022): the action refuses a turn that starts above it, and LimitContext
 * ends a run that grows above it with an answer. CompactConversation makes the history smaller in each step (ADR
 * 0023): the old tool results get one line, and the newest conversation summary replaces the turns that it covers.
 * The help articles of each earlier turn get one line too (ADR 0034).
 *
 * MaxTokens is the most the model may write in one answer; without it the SDK lets Anthropic write 64,000 tokens.
 * Timeout is the seconds the app waits for the AI provider, for each step. It must stay below the time limit of a
 * request (`max_execution_time` in config/octane.php, 30 seconds): above it, PHP stops the request with a 500 first.
 *
 * MaxSteps is the most requests to the AI provider in one answer (ADR 0015). Without it, the SDK takes 1.5 times
 * the count of tools: 5 with three tools, 8 with the five tools of a draft set. The limit is one number for each
 * tool set. The reason for 5:
 * - The longest good answer that we measured took 4 steps: three pages of ListTrips, then the answer. Since the
 *   tool results have a header with the count and the sum (ADR 0019), that question takes 2 steps, and a question
 *   about one trip of a list takes 3. The limit stays 5: the fifth step is the answer of a run that wanted more.
 * - One step took 3 to 5 seconds, so 5 steps take approximately 20 seconds, below the 30 seconds of Octane. The
 *   worst case is 5 times the timeout, 100 seconds. So a run that nobody reads live is on the AI queue (ADR 0016),
 *   and the timeout of its workers is above that worst case.
 * - Each step sends the whole context again: 4 steps took 67,000 input tokens, more than the daily budget of a
 *   user. The budget stops the next question, not this one. With the tool results of ADR 0019, the same question
 *   takes approximately 11,000.
 * AnswerOnTheLastStep gives the model no tool on the fifth step, so a run at the limit ends with an answer and not
 * with an empty text. AnswerData marks that answer as not complete.
 *
 * RepairToolCalls: a tool call with a name that no tool has gives the model the names of the tools as its result,
 * and the run continues. Without it, the SDK throws, and the user gets a 503 for a typing error of the model. The
 * corrected call uses one of the 5 steps: with an explicit MaxSteps, the SDK adds no step for the repair.
 *
 * WithoutBroadcasting: a queued run that is broadcast (QueueSupportRequestDraft) sends each event of the stream to
 * a channel, but not the result of a tool. The admin panel shows the name and the arguments of a tool call, from
 * the `tool_call` event. A result is the data of a rider, and the admin reads the trip in the admin panel. A result
 * is below MaxResultCharacters of its tool (ADR 0019), but a tool of a later module can be larger, and Reverb
 * refuses a message above 10,000 bytes.
 *
 * The prompt cache (ADR 0025): the tool definitions and the instructions are the same text for each user of one
 * channel and one task, in each step of each turn. CacheToolDefinitions and CacheInstructions put a cache marker at
 * the end of each of the two parts, so the AI provider keeps them, and a later request reads them at a small part
 * of the input price. providerOptions() puts a third marker on the last message (support.cache.history). The two
 * attributes work with Anthropic and Bedrock; an AI provider that caches without markers, such as OpenAI, ignores
 * them and reports the cached tokens in the same usage fields.
 * - Nothing that changes with the user, the day, or the request can enter the instructions or a tool definition:
 *   one character that is different starts a new cache. StableRequestStartTest holds this.
 * - The lifetime is the default of the AI provider, 5 minutes, and each read starts it again. A write costs 1.25
 *   times the input price, and one read pays for it; a lifetime of one hour costs 2 times, and needs two reads. The
 *   steps of a turn are seconds apart and each rider reads the same entry, so 5 minutes is enough in the hours with
 *   traffic. The attributes take a constant: a change of the lifetime is a change of the code.
 * Measured on omar-long: the start of a request was 4,736 tokens; the run wrote it one time and read it in each
 * other step, and the first step of the next rider read it too.
 */
#[CacheToolDefinitions]
#[CacheInstructions]
#[MaxTokens(2000)]
#[Timeout(20)]
#[MaxSteps(self::MaxSteps)]
#[RepairToolCalls]
#[WithoutBroadcasting(ToolResult::class)]
class SupportAgent implements Agent, Conversational, HasMiddleware, HasProviderOptions, HasTools
{
    use Promptable,
        RemembersConversations;

    /** The most steps of one answer. The reason is in the comment of the class. */
    public const int MaxSteps = 5;

    /** The user whose daily token budget the run uses. Null for a run that uses no budget. */
    private ?User $tokenUser = null;

    /** The conversation that the run continues. Null for a run with no history. */
    private ?Conversation $conversation = null;

    /** The newest summary of the conversation, read one time for each run: false before it is read. */
    private ConversationSummary|false|null $summary = false;

    /**
     * @param  ?User  $user  the user whose data the tools read: the user of the request, or the writer of a support request
     * @param  Channel  $channel  the app of that user: from the credential, or the channel of the support request
     * @param  SupportTask  $task  a direct answer to the user, or a draft answer for an admin
     * @param  ?TurnChunks  $turn  the chunks of the help articles of this run; null for a run with no block
     */
    public function __construct(
        private readonly ?User $user = null,
        private readonly Channel $channel = Channel::UserApp,
        private readonly SupportTask $task = SupportTask::Answer,
        private ?TurnChunks $turn = null,
    ) {}

    /**
     * The chunks of the help articles of this run: the block of the prompt, and the result of each search of the
     * model. One object for the run, also when the SDK builds the tools more than one time.
     */
    public function turn(): TurnChunks
    {
        return $this->turn ??= TurnChunks::none();
    }

    /**
     * Each step of the run counts in the daily token budget of this user, when the step ends.
     */
    public function countsTokensFor(User $user): static
    {
        $this->tokenUser = $user;

        return $this;
    }

    /**
     * The user whose daily token budget the run uses, or null when the run uses no budget.
     */
    public function tokenUser(): ?User
    {
        return $this->tokenUser;
    }

    /**
     * The run continues this stored conversation: the model gets its history before the prompt, and the SDK stores
     * the turn in the conversation, with the user of the agent as the participant.
     */
    public function continues(Conversation $conversation): static
    {
        $this->conversation = $conversation;
        $this->summary = false;

        return $this->continue($conversation->id, as: $this->user);
    }

    /**
     * The history of the conversation that the run continues: the messages of the earlier turns, as LoadConversation
     * read them. The SDK sends them before the prompt. Empty for a run with no conversation. It replaces the method
     * of the trait, which reads the last 100 rows again.
     *
     * @return list<Message>
     */
    public function messages(): iterable
    {
        return $this->conversation === null ? [] : $this->conversation->history;
    }

    /**
     * The parts of the instructions for the channel and the task, in the sequence of the layout (ADR 0021).
     */
    public function instructions(): string
    {
        return SupportInstructions::for($this->channel, $this->task)->text;
    }

    /**
     * The version of the instructions of the channel and the task: the first eight characters of their hash.
     */
    public function instructionsVersion(): string
    {
        return SupportInstructions::for($this->channel, $this->task)->version();
    }

    /**
     * The tool set of the channel and the task, each tool built for the user (ToolSet, ADR 0020). The search tool of
     * the help articles gets the chunks of this run. An agent without a user has no tools.
     *
     * @return list<Tool|ToolSearch>
     */
    public function tools(): iterable
    {
        return ToolSet::for($this->user, $this->channel, $this->task, $this->turn());
    }

    /**
     * The compaction of the history of the conversation (ADR 0023, ADR 0024): the kept turns and the maximum of
     * their tool results from the configuration, and the newest stored summary of the conversation. The check of
     * the context limit before the stream measures the messages that it gives, so the check and the first step
     * agree. The help articles of each earlier turn become one line with their slugs (HelpArticlesBlock, ADR 0034):
     * the stored prompt of a turn holds its articles, and the history must not send them again in each later turn.
     * The result of each search of an earlier turn becomes one line too (ADR 0042).
     */
    public function compaction(): CompactConversation
    {
        if ($this->summary === false) {
            $this->summary = $this->conversation === null ? null : ConversationSummary::latestFor($this->conversation->id);
        }

        return new CompactConversation(
            (int) config('support.conversations.keep_turns'),
            $this->summary?->block(),
            $this->summary === null ? 0 : $this->summary->through_turn,
            (int) config('support.conversations.max_kept_result_characters'),
            $this->conversation === null ? 1 : $this->conversation->firstTurn,
            HelpArticlesBlock::asOneLine(...),
            fn (string $tool, string $result): string => $tool === class_basename(FindHelpArticles::class) ? HelpArticlesBlock::searchAsOneLine($result) : $result,
        );
    }

    /**
     * The options for the AI provider: with Anthropic, a cache marker for the messages when support.cache.history
     * is on. Anthropic puts it on the last block of the request, so the next step of the turn reads this whole
     * request from the cache. Bedrock refuses the marker of the messages, and the other AI providers cache without
     * markers: they get no options.
     *
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        if ($provider !== Lab::Anthropic || ! config('support.cache.history')) {
            return [];
        }

        return ['cache_control' => ['type' => 'ephemeral']];
    }

    /**
     * The middleware of each step. On the last step, the model answers and calls no tool. CompactConversation makes
     * the history smaller before the context limit measures it, and a step above the limit ends the run with an
     * answer (ADR 0022, ADR 0023). The context inspector is last, so it records the step that the AI provider gets.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new AnswerOnTheLastStep,
            $this->compaction(),
            new LimitContext(ContextLimit::tokens()),
            new InspectContext(self::class, $this->user?->id, $this->channel->value, $this->task->value, $this->conversation?->id, $this->conversation?->turn),
        ];
    }
}
