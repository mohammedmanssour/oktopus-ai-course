<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\SimilaritySearch;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Enums\RetrievalMode;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Users\Enums\Channel;

/**
 * The search tool of the help articles (ADR 0042): SupportAgent searches the help articles with a query that the
 * model writes. The retrieval mode gives its role (RetrievalMode, ADR 0046):
 *
 * - `block_and_tool`: code already searched before the prompt, with the words of the user (RetrieveHelpArticles, ADR
 *   0034). This tool is the second search, for a question whose subject is not in the words of the user: a tool result
 *   gave it, such as a trip that the driver cancelled.
 * - `tool`: code did not search. This tool is the only search, so its description tells the model to call it before it
 *   states a rule.
 *
 * It is the SimilaritySearch tool of the SDK, with its own closure and its own result. The form of the documentation,
 * `SimilaritySearch::usingModel(HelpArticleChunk::class, 'embedding')`, does not fit Oktopus:
 *
 * - It has no access rule. Without a query closure, it reads each row of the table: a rider gets a chunk of an
 *   admin policy.
 * - Its minimum similarity is 0.6 and its limit is 15. Oktopus measured its minimum at 0.35, and each chunk of a
 *   result costs tokens in each later step.
 * - It gives the text of the query to the query builder, which makes its own embedding request: not through
 *   EmbedTexts (ADR 0031), with no input type, no limits, and the exceptions of the SDK.
 * - It returns each column of each row as JSON.
 *
 * So the closure calls RetrieveHelpArticles, the action of the block. Oktopus has one vector search of the help
 * articles (SearchHelpArticleChunks), with one filter and one minimum, for the search page, the block, and this tool.
 *
 * A tool is a permission (ADR 0020). This tool reads no data of a user, so it does not start at a user (ADR 0014).
 * It starts at the channel of the run: the audience filter of the search comes from it. The channel is not an
 * argument of the tool. The model writes the query and nothing else, so it cannot select the audience.
 *
 * The result has the form of the block of a prompt (HelpArticlesBlock): `<help_articles>` with one `<help_article>`
 * for each article. So the rules of the block, the source line, and the one line of an earlier turn serve the two
 * ways of retrieval.
 *
 * - A query below 3 or above 300 characters is a message to the model, not a search.
 * - One run can search `support.articles.tool.max_searches` times. The next call makes no request, and its result
 *   says so. The step limit of the agent is the last guard, not the first.
 * - When the embedding provider failed and the keyword search found chunks, a line above them says so (ADR 0050).
 * - A search with no result, and a search that failed, each give one line. A failed search does not stop the run:
 *   the answer says that the help articles are not available now.
 * - The run counts its searches and holds their chunks in TurnChunks, which the action that builds the agent gives
 *   to the tool. The check of a source reads it after the run (ADR 0041).
 * - TurnChunks holds the budget of the turn (ADR 0043). The result has only the chunks that the turn does not have
 *   and that fit the budget. It names the articles of the other ones, and it says how many were left out.
 *
 * The text of each query goes to the embedding provider. The model writes it from a tool result, so it can hold
 * words of a trip of the user. The description tells the model to write no id, no name, and no amount.
 */
final class FindHelpArticles extends SimilaritySearch
{
    /**
     * The most characters of a result: a block at `support.articles.context.max_tokens` (2,500 estimated tokens, which
     * are approximately 6,150 characters of text), its tags, the line of the keyword search, and the two lines about the
     * chunks that are not in it. A test holds it.
     */
    public const int MaxResultCharacters = 6_850;

    public const string NoMatch = 'No help article matches this search.';

    public const string Unavailable = 'The search of the help articles failed. No help article is available now. Do not search again for this message.';

    public const string TooManySearches = 'You searched the help articles %d times for this message. This is the maximum. Answer from the results that you have.';

    public function __construct(
        public readonly Channel $channel,
        private readonly TurnChunks $turn,
    ) {
        // A static closure: it holds the channel and not the tool, so the tool has no reference to itself.
        parent::__construct(using: static fn (string $query): RetrievedHelpArticlesData => RetrieveHelpArticles::make()->handle($channel, $query, self::limit()));
    }

    /**
     * The most chunks of one result.
     */
    public static function limit(): int
    {
        return max(1, (int) config('support.articles.tool.limit'));
    }

    /**
     * The most searches of one run.
     */
    public static function maxSearches(): int
    {
        return max(1, (int) config('support.articles.tool.max_searches'));
    }

    /**
     * The model reads this text with the instructions: it says what the tool returns, when to call it, and how to
     * write the query. It has no value that changes with the user or the request (ADR 0025). It changes with the
     * retrieval mode, as the instructions do: a tool that says "code already searched" is false with no block.
     */
    public function description(): string
    {
        return 'Searches the help articles of Oktopus with a query that you write, and returns the parts of the articles that are nearest to the query, '
            .'in a block <help_articles>. '
            .(RetrievalMode::configured()->hasBlock()
                ? 'Code already searched with the words of the newest message: the block of that message has the result. '
                    .'Call this tool when a tool result gave you the subject of the message, and the block does not give the rule for that subject. '
                : 'Code did not search for the newest message. '
                    .'Call this tool before you answer when the answer needs a rule of Oktopus, a reason, a cost, or a step in the app. ')
            .'You can search '.self::maxSearches().' times for one message.';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description(
                'One full question in English, in the words of a rider or a driver, with '
                .(RetrievalMode::configured()->hasBlock() ? 'the subject that the tool result gave' : 'its subject').': "Why is the final fare of my trip higher than the estimate?". '
                .'Write no id, no name, no date, and no amount.'
            )->required(),
        ];
    }

    /**
     * @throws ValidationException when the query is not a text of 3 to 300 characters
     */
    public function handle(Request $request): string
    {
        $request->validate(['query' => [
            'required',
            'string',
            'min:'.(int) config('support.articles.search.min_question_length'),
            'max:'.(int) config('support.articles.search.max_question_length'),
        ]]);

        if ($this->turn->searches() >= self::maxSearches()) {
            return sprintf(self::TooManySearches, $this->turn->searches());
        }

        /** @var RetrievedHelpArticlesData $retrieved */
        $retrieved = $this->search($request);

        $search = $this->turn->addSearch($retrieved->chunks);

        return match (true) {
            $retrieved->status === RetrievalStatus::Unavailable => self::Unavailable,
            $retrieved->chunks === [] => self::NoMatch,
            default => HelpArticlesBlock::forSearch($search, $retrieved->status),
        };
    }
}
