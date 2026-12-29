<?php

namespace Modules\Support\Evals;

use InvalidArgumentException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Actions\RerankTexts;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\HasMetrics;
use Modules\Ai\Evals\Metric;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;
use Modules\Ai\Evals\Scorers\IncludesOneOf;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Support\Actions\DivideQuestion;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Actions\SearchHelpArticleChunks;
use Modules\Support\Actions\SearchHelpArticles;
use Modules\Support\Actions\WriteHypotheticalAnswer;
use Modules\Support\Actions\WriteSearchQuestion;
use Modules\Support\Agents\HypotheticalAnswerAgent;
use Modules\Support\Agents\SearchQuestionAgent;
use Modules\Support\Agents\SubQuestionAgent;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\FoundHelpArticleData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\ChunkSearchMode;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\Enums\HydeMode;
use Modules\Support\Enums\ParentTextMode;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Enums\SearchQuestionMode;
use Modules\Support\Evals\Scorers\HasEachPart;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\Models\HelpArticle;
use Modules\Users\Enums\Channel;

/**
 * Measures the retrieval of the help articles alone, with no text model (ADR 0036). A wrong answer from the articles
 * has two possible causes: the search gave the wrong articles, or the model used the correct articles badly. This
 * eval measures the first cause, so the eval `answers` can measure the second.
 *
 * The dataset is the question set: each case is a question in the words of a user, in one app, with the articles that
 * answer it (`expected.articles`). A question that two articles answer accepts the two. The question set is also the
 * source of the questions of the eval `answers` (AnswersEval reads them by their id).
 *
 * A case runs the retrieval of the prompt (RetrieveHelpArticles), with the channel of the case and the settings of the
 * configuration: the minimum similarity, the limit, and the maximum tokens of the block. The block holds chunks (ADR
 * 0037), and a label names an article. So a field reads the articles that the chunks of the block came from:
 *
 * - `hit_at_1`: the nearest chunk of the block is a chunk of an accepted article.
 * - `hit_at_k`: the block has a chunk of an accepted article. k is the limit of the block in chunks,
 *   `support.articles.context.limit`. The maximum tokens can keep a chunk out of the block, so the hit at k is a hit
 *   of the prompt, not of the search. A hit says that the block has text of the correct article. It does not say
 *   that the block has the part of the article that answers the question.
 * - `hit_passage`: one chunk of the block came from an accepted article and holds each text of the passage
 *   (`expected.passage`, ADR 0038). A passage is the exact texts that a reader needs together, such as the name of a
 *   column and a cell below it. A cut between the two fails the field. The label names no chunk, so it stays correct
 *   when the chunker changes.
 * - `hit_parts`: for a message with two parts or more (`expected.parts`, ADR 0053), the block has the answer of each part
 *   that an article answers. A part with a passage needs a chunk with the passage, and a part with no passage needs a chunk
 *   of an accepted article. `hit_at_k` passes with one part only, so it cannot see a missing part.
 * - `hit_candidates`: with the reranker on, the candidates of the first stage have the answer (ADR 0054): a chunk with the
 *   passage, or a chunk of an accepted article when the case has no passage. A failure here is a failure of the first stage.
 *   When this field passes and the block has no answer, the reranker or its minimum score removed the chunk.
 * - `empty`: for a case that accepts no article, the block is empty. No article answers the question, so each
 *   chunk in the block is text that the model can use for a wrong answer, and tokens that the user pays for.
 * - `readable`: the app of the case can read each chunk of the block now: the audience of the chunk and the current
 *   audience of its article permit it (ADR 0047). It is not a score of the search. A chunk that fails is a leak, so
 *   the field must pass for each case.
 *
 * Each case scores `readable`. A case scores `hit_at_1` and `hit_at_k` when it accepts an article, `hit_passage` when it
 * also has a passage, `hit_parts` when it has parts, `hit_candidates` when it accepts an article, has no parts, and the
 * reranker is on, and `empty` when it accepts none.
 *
 * The run stores each chunk of the block with its slug, its position, and its similarity, the estimated tokens of the
 * block, and the chunks that did not fit. It also stores a ranking: a search of the 10 best articles with no minimum,
 * and the rank of the first accepted article in it. So a miss shows how far the article was. The last keys of the
 * stored answer are the values that the scorers read.
 *
 * A case with a passage also stores `passage_rank` (ADR 0049): the position of the first chunk that holds the passage, in
 * the chunk search with the minimum similarity of the configuration and with no limit of the block. It is null when the
 * search does not return the chunk. The metrics (metrics()) come from it:
 *
 * - `recall_at_5`, `recall_at_10`, and `recall_at_20`: the share of the cases whose passage is in the first chunks. It
 *   measures a stage that collects candidates.
 * - `mrr`, the mean reciprocal rank: it measures a stage that orders them.
 *
 * The version of a run (instructionsVersion) is the version of the settings: the embedding model, the dimensions, the
 * search mode, the three settings of the block, the name and the settings of the chunker, and the hash of each article with current
 * chunks. A score compares only with a score of the same version: a score of whole articles is not a score of chunks.
 *
 * A case of the group `follow_up` has turns before its question (`input.history`, ADR 0045). The run makes the search
 * question of the message as the chat does (WriteSearchQuestion), and stores it. With the mode `written`, each such case
 * makes one request to the small model too. The cost of the run does not count it, and the stored case has its tokens.
 *
 * Each case makes one embedding request at most: the ranking embeds the question, and the two other searches read the
 * vector from the cache. A repeated run reads each question from the cache and costs nothing.
 *
 * With the sub-question step on (DivideQuestion, ADR 0053), each case makes one request to the small model, and the run
 * stores the parts. The block has the merge of their searches. `rank`, `ranking`, and `passage_rank` still read one search
 * with the complete message: they measure the two stages of the search, and `hit_passage` and `hit_parts` measure the step.
 *
 * With a mode of HyDE on (WriteHypotheticalAnswer, ADR 0054), each case makes one more request to the small model, and one
 * embedding request that no cache has. The run stores the hypothetical answer: the questions are not from real users. The
 * block, `candidate_rank`, and `passage_rank` use its vector, and `rank` and `ranking` read the vector of the question.
 *
 * With a mode of parent text on (AddParentText, ADR 0055), the block also has the text around its best chunk, and the run
 * stores each such chunk with `parent_text` true and no similarity. `hit_passage` and `hit_parts` count it, because the model
 * reads it. `passage_rank` does not: it measures the search.
 *
 * With the reranker (ADR 0052), the block and `passage_rank` have the order of the reranker and its minimum score. The
 * ranking has its own minimum, so it stays a search of the first stage. The first of the two reranked searches makes the
 * request, and the second one reads the scores from the cache. `rerank_tokens` has the tokens. The cost of the run does not
 * count them: it has the price of the embedding model. A failed reranker is an error of the case, and not a score.
 */
final class RetrievalEval implements AgentEval, HasMetrics
{
    public const string DatasetPath = 'resources/evals/questions.json';

    /**
     * The groups of the question set. Read the score of each group alone: a score of the whole set hides the group
     * that fails.
     *
     * - `answered`: a question that a help article answers, in the words of a user.
     * - `long`: a question about one part of a long article, such as one row of a table.
     * - `none`: a question about Oktopus that no article answers. It accepts no article.
     * - `off`: a question that is not about Oktopus. It accepts no article.
     * - `follow_up`: a message with one turn or more before it. Most of them do not name their subject. Some are controls:
     *   a message that names its subject, and a message that needs no article and accepts none.
     * - `exact`: a question with an exact term: a code, or a message that the app shows. Some have the term with an error,
     *   or with no mark. Its controls have a term that no article of the app has, and they accept none.
     * - `two_part`: a message with two questions or three, each with its own label in `expected.parts`. Its controls have one
     *   subject and the word "and", and they have no parts.
     * - `short`: a message of one to three words, such as "cash?". Its controls are about a subject that no article answers, and
     *   they accept none.
     * - `around`: one question whose answer needs two chunks of one article. Each chunk has its own label in
     *   `expected.parts`, so `hit_parts` shows a block with one chunk and not the other.
     *
     * @var list<string>
     */
    public const array Groups = ['answered', 'long', 'none', 'off', 'follow_up', 'exact', 'two_part', 'short', 'around'];

    /**
     * The groups whose cases accept no article.
     *
     * @var list<string>
     */
    public const array GroupsWithNoArticle = ['none', 'off'];

    /**
     * The k of each recall. The block has 5 chunks (ADR 0055), and the reranker reads 20 candidates (ADR 0052).
     *
     * @var list<int>
     */
    public const array RecallAt = [5, 10, 20];

    public static function name(): string
    {
        return 'retrieval';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile(module_path('Support', self::DatasetPath));
    }

    /**
     * The recall and the mean reciprocal rank of the cases with a passage. A case with no passage is not in them, and a
     * case whose passage the search did not return is a miss.
     */
    public function metrics(array $answers): array
    {
        $ranks = [];

        foreach ($answers as $answer) {
            if ($answer !== null && array_key_exists('passage_rank', $answer)) {
                $ranks[] = $answer['passage_rank'];
            }
        }

        return [
            ...array_map(fn (int $k): Metric => Metric::recallAt($k, $ranks), self::RecallAt),
            Metric::meanReciprocalRank($ranks),
        ];
    }

    public function modelKind(): ModelKind
    {
        return ModelKind::Embedding;
    }

    /**
     * The version of the settings that the retrieval uses now.
     */
    public function instructionsVersion(): string
    {
        $provider = (string) config('ai.default_for_embeddings');

        return substr(hash('sha256', json_encode([
            'model' => EmbedTexts::model(),
            'dimensions' => (int) config("ai.providers.{$provider}.models.embeddings.dimensions"),
            'min_similarity' => (float) config('support.articles.search.min_similarity'),
            'limit' => RetrieveHelpArticles::limit(),
            'max_tokens' => RetrieveHelpArticles::maxTokens(),
            'chunker' => app(Chunker::class)->settings(),
            ...self::searchModeSettings(),
            ...self::rerankSettings(),
            ...self::subQuestionSettings(),
            ...self::hydeSettings(),
            ...self::parentTextSettings(),
            ...self::searchQuestionSettings(),
            'articles' => HelpArticle::query()->withCurrentChunks()->orderBy('slug')->pluck('content_hash', 'slug')->all(),
        ], JSON_THROW_ON_ERROR)), 0, 8);
    }

    /**
     * The embedding model of the configuration. The vectors of the chunks come from it, so a question with a vector
     * of a different model finds nothing that compares. A different model needs new chunks for each article first.
     *
     * @throws InvalidArgumentException when the option names a different model
     */
    public function model(?string $model): string
    {
        $configured = EmbedTexts::model();

        if ($model !== null && $model !== $configured) {
            throw new InvalidArgumentException(sprintf(
                'The chunks of the help articles have vectors of %s, so the retrieval eval measures %s only. To measure %s, set it in config/ai.php and run support:articles:ingest --all first.',
                $configured,
                $configured,
                $model,
            ));
        }

        return $configured;
    }

    /**
     * @throws DatasetNotValidException when the case has no known channel, no question, no list of articles, or a passage that is not a list of texts
     */
    public function task(EvalCase $case, ?string $model): Output
    {
        $channel = self::channel($case);
        $question = self::question($case);
        $accepted = self::accepted($case);
        $history = self::history($case);

        if (RetrieveHelpArticles::limit() === 0) {
            return Output::error('The block is off: support.articles.context.limit is 0, or support.articles.mode is tool.');
        }

        $search = DivideQuestion::make()->handle(WriteSearchQuestion::make()->handle($question, $history));

        if ($search->division_failed) {
            return Output::error('The small model failed to divide the message. This is not a score of the sub-question step.');
        }

        $search = WriteHypotheticalAnswer::make()->handle($search, $channel);

        if ($search->hypothetical_answer_failed) {
            return Output::error('The small model failed to write the hypothetical answer. This is not a score of HyDE.');
        }

        try {
            $ranking = SearchHelpArticles::make()->handle($channel, HelpArticleSearchData::fromArray([
                'question' => $search->text,
                'user_text' => $search->user_text,
                'limit' => (int) config('support.articles.search.max_limit'),
                'min_similarity' => 0.0,
            ]));
            $passageRank = self::passageRank($case, $channel, $search, $accepted);
            $candidateRank = self::candidateRank($case, $channel, $search, $accepted);
        } catch (HelpArticleSearchUnavailableException $exception) {
            return Output::error(sprintf('The search is unavailable (%s).', class_basename($exception->getPrevious() ?? $exception)));
        }

        if ($ranking->origin === ChunkSearchOrigin::Keyword) {
            return Output::error('The embedding provider failed, and the keyword search answered. This is not a score of the search.');
        }

        $block = RetrieveHelpArticles::make()->forQuestion($channel, $search);

        if (! in_array($block->status, [RetrievalStatus::Completed, RetrievalStatus::NotNeeded], true)) {
            return Output::error(sprintf('The retrieval did not complete: %s.', $block->status->value));
        }

        if ($block->rerank_failed) {
            return Output::error('The reranker failed, and the search gave its own order. This is not a score of the reranker.');
        }

        $slugs = $block->slugs();
        $ranked = array_map(fn (FoundHelpArticleData $found): string => $found->article->slug, $ranking->articles);
        $rank = null;

        foreach ($ranked as $index => $slug) {
            if (in_array($slug, $accepted, true)) {
                $rank = $index + 1;

                break;
            }
        }

        return Output::of(
            [
                'block' => array_map(fn (FoundHelpArticleChunkData $found): array => [
                    'slug' => $found->chunk->article->slug,
                    'position' => $found->chunk->position,
                    ...($found->is_parent_text ? ['parent_text' => true] : ['similarity' => round((float) $found->similarity, 3)]),
                    ...($found->score === null ? [] : ['score' => round($found->score, 3)]),
                ], $block->chunks),
                'block_tokens' => $block->estimated_tokens,
                ...($block->rerank_tokens === 0 ? [] : ['rerank_tokens' => $block->rerank_tokens]),
                'not_fit' => $block->not_fit,
                'rank' => $rank,
                ...$passageRank,
                ...$candidateRank,
                'ranking' => self::articles($ranking->articles),
                ...self::division($search),
                ...self::hyde($search),
                ...($history === [] ? [] : ['search_question' => [
                    'text' => $search->text,
                    'origin' => $search->origin->value,
                    'needs_help_articles' => $search->needs_help_articles,
                    'input_tokens' => $search->input_tokens,
                    'output_tokens' => $search->output_tokens,
                ]]),
                ...($accepted === [] ? ['empty' => $slugs] : [
                    'hit_at_1' => array_slice($slugs, 0, 1),
                    'hit_at_k' => $slugs,
                    ...self::passageTexts($case, $accepted, $block->chunks),
                    ...self::partsFound($case, $block->chunks),
                    ...($candidateRank === [] ? [] : ['hit_candidates' => $candidateRank['candidate_rank'] !== null]),
                ]),
                'readable' => self::notReadable($channel, $block->chunks),
            ],
            $ranking->tokens,
            0,
        );
    }

    /**
     * Three scorers compare with one label of the case, its accepted articles: the first article of the block for
     * the hit at 1, and each article of the block for the hit at k. The output has the two keys only for a case that
     * accepts an article, so a case that accepts none scores no hit. Such a case has the key `empty`: its block must
     * equal its accepted articles, which are an empty list. The scorer of the passage compares with the passage of
     * the case: the texts that the best chunk holds must equal it. The scorer of the parts compares with the parts of
     * the case: the block must have each part that an article answers. The scorer of the candidates reads no label:
     * the output has its key only for a case with a rank of the candidates, and the value must be true. The last
     * scorer reads no label also: for each case, the chunks that the app cannot read must be an empty list.
     */
    public function scorers(): array
    {
        return [
            IncludesOneOf::field('hit_at_1')->expectedIn('articles'),
            IncludesOneOf::field('hit_at_k')->expectedIn('articles'),
            Equals::field('hit_passage')->expectedIn('passage'),
            HasEachPart::field('hit_parts')->expectedIn('parts'),
            ExactMatch::field('hit_candidates')->expecting(true),
            Equals::field('empty')->expectedIn('articles'),
            Equals::field('readable')->expecting([]),
        ];
    }

    /**
     * The app of the case. Each app retrieves: the user app and the driver app for the assistant, and the admin panel
     * for the search page of an admin.
     *
     * @throws DatasetNotValidException when the case has no known channel
     */
    public static function channel(EvalCase $case): Channel
    {
        return Channel::tryFrom((string) ($case->input['channel'] ?? ''))
            ?? throw new DatasetNotValidException("The case {$case->id} has no channel of Oktopus: user-app, driver-app, or admin-panel.");
    }

    /**
     * @throws DatasetNotValidException when the case has no question
     */
    public static function question(EvalCase $case): string
    {
        $question = trim((string) ($case->input['question'] ?? ''));

        if ($question === '') {
            throw new DatasetNotValidException("The case {$case->id} has no question.");
        }

        return $question;
    }

    /**
     * The messages of the turns before the question of the case, from `input.history`. A first message has none. A turn of
     * a case has the two texts that the search question can read: the question and the answer.
     *
     * @return list<Message>
     *
     * @throws DatasetNotValidException when the history is not a list of turns with a question and an answer
     */
    public static function history(EvalCase $case): array
    {
        $turns = $case->input['history'] ?? [];

        if (! is_array($turns) || ! array_is_list($turns)) {
            throw new DatasetNotValidException("The case {$case->id} has an input.history that is not a list of turns.");
        }

        $messages = [];

        foreach ($turns as $turn) {
            if (! is_array($turn) || ! is_string($turn['question'] ?? null) || ! is_string($turn['answer'] ?? null)) {
                throw new DatasetNotValidException("The case {$case->id} has a turn in input.history with no question or no answer.");
            }

            array_push($messages, new UserMessage($turn['question']), new AssistantMessage($turn['answer']));
        }

        return $messages;
    }

    /**
     * The settings of the search: its mode, and the values of the merge in a hybrid mode (ADR 0051).
     *
     * @return array<string, float|int|string>
     */
    public static function searchModeSettings(): array
    {
        $mode = ChunkSearchMode::configured();

        return ['search_mode' => $mode->value, ...($mode === ChunkSearchMode::Vector ? [] : [
            'hybrid_candidates' => (int) config('support.articles.search.hybrid.candidates'),
            'hybrid_keyword_weight' => (float) config('support.articles.search.hybrid.keyword_weight'),
        ])];
    }

    /**
     * The settings of the reranker (ADR 0052). With the reranker off, there is none: the version is then the version of a
     * run from before the reranker, and the two runs compare.
     *
     * @return array<string, float|int|string>
     */
    public static function rerankSettings(): array
    {
        return config('support.articles.rerank.enabled') ? [
            'rerank_model' => RerankTexts::model(),
            'rerank_candidates' => (int) config('support.articles.rerank.candidates'),
            'rerank_min_score' => (float) config('support.articles.rerank.min_score'),
        ] : [];
    }

    /**
     * The settings of the sub-question step (ADR 0053). With the step off, there is none, as for the reranker.
     *
     * @return array<string, bool|int|string>
     */
    public static function subQuestionSettings(): array
    {
        return DivideQuestion::isOn() ? [
            'sub_question_model' => (string) config('support.articles.sub_questions.model'),
            'sub_question_instructions' => (new SubQuestionAgent)->instructionsVersion(),
            'sub_question_limit' => (int) config('support.articles.sub_questions.limit'),
            'sub_question_only_with_signs' => (bool) config('support.articles.sub_questions.only_with_signs'),
        ] : [];
    }

    /**
     * What the sub-question step did with the message, as a run stores it: the parts, and whether it failed. Nothing when the
     * step is off.
     *
     * @return array{parts?: list<string>, division_failed?: bool}
     */
    public static function division(?SearchQuestionData $search): array
    {
        return DivideQuestion::isOn() && $search !== null ? ['parts' => $search->parts, 'division_failed' => $search->division_failed] : [];
    }

    /**
     * The settings of HyDE (ADR 0054). With the mode `off`, there is none, as for the reranker.
     *
     * @return array<string, string>
     */
    public static function hydeSettings(): array
    {
        return WriteHypotheticalAnswer::isOn() ? [
            'hyde_mode' => HydeMode::configured()->value,
            'hyde_model' => (string) config('support.articles.hyde.model'),
            'hyde_instructions' => (new HypotheticalAnswerAgent)->instructionsVersion(),
        ] : [];
    }

    /**
     * What HyDE did with the message, as a run stores it. Nothing when the mode is `off`. Only an eval stores the text: its
     * questions are not from real users.
     *
     * @return array{hypothetical_answer?: ?string, hypothetical_answer_failed?: bool}
     */
    public static function hyde(?SearchQuestionData $search): array
    {
        return WriteHypotheticalAnswer::isOn() && $search !== null ? ['hypothetical_answer' => $search->hypothetical_answer, 'hypothetical_answer_failed' => $search->hypothetical_answer_failed] : [];
    }

    /**
     * The settings of the parent text (ADR 0055). With the mode `none`, there is none, as for the reranker.
     *
     * @return array<string, string>
     */
    public static function parentTextSettings(): array
    {
        $mode = ParentTextMode::configured();

        return $mode === ParentTextMode::None ? [] : ['parent_mode' => $mode->value];
    }

    /**
     * The settings of the search question: its mode, and what writes it in the mode `written`.
     *
     * @return array<string, int|string>
     */
    private static function searchQuestionSettings(): array
    {
        $mode = SearchQuestionMode::configured();

        return ['search_question' => $mode->value, ...($mode === SearchQuestionMode::Written ? [
            'search_question_model' => (string) config('support.conversations.search_question.model'),
            'search_question_instructions' => (new SearchQuestionAgent)->instructionsVersion(),
            'earlier_turns' => WriteSearchQuestion::earlierTurns(),
        ] : [])];
    }

    /**
     * The slugs of the articles that answer the question of the case.
     *
     * @return list<string>
     *
     * @throws DatasetNotValidException when the case has no list of articles
     */
    public static function accepted(EvalCase $case): array
    {
        $articles = $case->expected['articles'] ?? null;

        if (! is_array($articles) || ! array_is_list($articles)) {
            throw new DatasetNotValidException("The case {$case->id} has no list of accepted articles in expected.articles.");
        }

        return array_map(strval(...), $articles);
    }

    /**
     * The passage of the case: the exact texts of an accepted article that one chunk must hold together. An empty
     * list: the case has no passage.
     *
     * @return list<string>
     *
     * @throws DatasetNotValidException when the passage is not a list of texts, or it is empty
     */
    public static function passage(EvalCase $case): array
    {
        if (! $case->hasExpectedValueFor('passage')) {
            return [];
        }

        $passage = $case->expected['passage'];

        if (! is_array($passage) || ! array_is_list($passage) || $passage === [] || array_filter($passage, fn (mixed $text): bool => ! is_string($text) || $text === '') !== []) {
            throw new DatasetNotValidException("The case {$case->id} has no list of texts in expected.passage.");
        }

        return $passage;
    }

    /**
     * The parts of the message of the case (`expected.parts`), in the sequence of the message. Each part has its question
     * as a person wrote it, its accepted articles, and its passage. A part that no article answers accepts none. An empty
     * list: the message has one subject.
     *
     * @return list<array{question: string, articles: list<string>, passage: list<string>}>
     *
     * @throws DatasetNotValidException when the case has fewer than two parts, or a part with no question or no list of articles
     */
    public static function parts(EvalCase $case): array
    {
        if (! $case->hasExpectedValueFor('parts')) {
            return [];
        }

        $parts = $case->expected['parts'];

        if (! is_array($parts) || ! array_is_list($parts) || count($parts) < 2) {
            throw new DatasetNotValidException("The case {$case->id} has no list of two parts or more in expected.parts.");
        }

        return array_map(function (mixed $part) use ($case): array {
            if (! is_array($part) || ! is_string($part['question'] ?? null) || trim($part['question']) === '') {
                throw new DatasetNotValidException("The case {$case->id} has a part with no question.");
            }

            $label = new EvalCase($case->id, $case->source, $case->input, array_diff_key($part, ['question' => true]));

            return ['question' => $part['question'], 'articles' => self::accepted($label), 'passage' => self::passage($label)];
        }, $parts);
    }

    /**
     * The key `hit_parts` of the output, or no key when the message has one subject, or when no article answers a part.
     * Its value is the names of the parts whose answer is in the block, so a failure shows which part is missing. The
     * scorer gives the names (HasEachPart). A part that no article answers is not in the value.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks
     * @return array{hit_parts?: list<string>}
     */
    private static function partsFound(EvalCase $case, array $chunks): array
    {
        $answered = 0;
        $found = [];

        foreach (self::parts($case) as $index => $part) {
            if ($part['articles'] === []) {
                continue;
            }

            $answered++;

            if (array_any($chunks, fn (FoundHelpArticleChunkData $chunk): bool => in_array($chunk->chunk->article->slug, $part['articles'], true)
                && array_all($part['passage'], fn (string $text): bool => str_contains($chunk->chunk->content, $text)))) {
                $found[] = HasEachPart::partName($index + 1, $part['articles']);
            }
        }

        return $answered === 0 ? [] : ['hit_parts' => $found];
    }

    /**
     * The key `hit_passage` of the output, or no key when the case has no passage. Its value is the texts of the
     * passage that the best chunk holds, so a failure shows which text is missing. The best chunk is the chunk of an
     * accepted article that holds the most texts.
     *
     * @param  list<string>  $accepted
     * @param  list<FoundHelpArticleChunkData>  $chunks
     * @return array{hit_passage?: list<string>}
     */
    private static function passageTexts(EvalCase $case, array $accepted, array $chunks): array
    {
        $passage = self::passage($case);

        if ($passage === []) {
            return [];
        }

        $best = [];

        foreach ($chunks as $found) {
            if (in_array($found->chunk->article->slug, $accepted, true)) {
                $texts = array_values(array_filter($passage, fn (string $text): bool => str_contains($found->chunk->content, $text)));
                $best = count($texts) > count($best) ? $texts : $best;
            }
        }

        return ['hit_passage' => $best];
    }

    /**
     * The position of the first chunk that holds the passage, as `passage_rank`, or nothing for a case with no passage.
     * The search has the minimum similarity of the configuration and the largest limit of a chunk search. So the rank does
     * not change with the limit of the block, and it is null for a chunk below the minimum. It is also null when no
     * search is necessary for the message, because the assistant then gets no chunk.
     *
     * @param  list<string>  $accepted
     * @return array{passage_rank?: ?int}
     *
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question
     */
    private static function passageRank(EvalCase $case, Channel $channel, SearchQuestionData $search, array $accepted): array
    {
        $passage = self::passage($case);

        if ($passage === []) {
            return [];
        }

        if (! $search->needs_help_articles) {
            return ['passage_rank' => null];
        }

        $found = SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray(['question' => $search->text, 'user_text' => $search->user_text, 'hypothetical_answer' => $search->hypothetical_answer]));

        foreach ($found->chunks as $index => $chunk) {
            if (self::passageTexts($case, $accepted, [$chunk]) === ['hit_passage' => $passage]) {
                return ['passage_rank' => $index + 1];
            }
        }

        return ['passage_rank' => null];
    }

    /**
     * The position of the first candidate that has the answer, as `candidate_rank`, in the order of the first stage. It is
     * null when no candidate has it: the reranker cannot find a chunk that it does not get. Nothing for a case with no
     * accepted article or with parts, for a message that needs no search, and with the reranker off.
     *
     * The search has the minimum similarity 0, which is the first stage with no reranker (SearchHelpArticleChunks). Its vectors
     * come from the cache.
     *
     * @param  list<string>  $accepted
     * @return array{candidate_rank?: ?int}
     *
     * @throws HelpArticleSearchUnavailableException when the AI provider could not embed the question
     */
    private static function candidateRank(EvalCase $case, Channel $channel, SearchQuestionData $search, array $accepted): array
    {
        if ($accepted === [] || self::parts($case) !== [] || ! $search->needs_help_articles || ! config('support.articles.rerank.enabled')) {
            return [];
        }

        $found = SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray([
            'question' => $search->text,
            'user_text' => $search->user_text,
            'hypothetical_answer' => $search->hypothetical_answer,
            'limit' => SearchHelpArticleChunks::rerankCandidates(),
            'min_similarity' => 0.0,
        ]));
        $passage = self::passage($case);

        foreach ($found->chunks as $index => $chunk) {
            if (in_array($chunk->chunk->article->slug, $accepted, true) && array_all($passage, fn (string $text): bool => str_contains($chunk->chunk->content, $text))) {
                return ['candidate_rank' => $index + 1];
            }
        }

        return ['candidate_rank' => null];
    }

    /**
     * The chunks that the app cannot read now, as `slug#position`. The check is in PHP and not in the query, so it also
     * finds an error of the query.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks
     * @return list<string>
     */
    private static function notReadable(Channel $channel, array $chunks): array
    {
        $audiences = HelpArticleAudience::readableIn($channel);
        $found = [];

        foreach ($chunks as $chunk) {
            $article = $chunk->chunk->article;

            if (! in_array($chunk->chunk->audience, $audiences, true) || ! in_array($article->audience, $audiences, true)) {
                $found[] = "{$article->slug}#{$chunk->chunk->position}";
            }
        }

        return $found;
    }

    /**
     * @param  list<FoundHelpArticleData>  $articles
     * @return list<array{slug: string, similarity: float}>
     */
    private static function articles(array $articles): array
    {
        return array_map(fn (FoundHelpArticleData $found): array => [
            'slug' => $found->article->slug,
            'similarity' => round($found->similarity, 3),
        ], $articles);
    }
}
