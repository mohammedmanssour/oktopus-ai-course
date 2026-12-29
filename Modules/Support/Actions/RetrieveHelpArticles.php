<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Context\ContextEstimate;
use Modules\Ai\Context\ContextSizes;
use Modules\Support\Data\FoundHelpArticleChunkData;
use Modules\Support\Data\HelpArticleChunkSearchResultData;
use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Enums\ChunkSearchOrigin;
use Modules\Support\Enums\RetrievalMode;
use Modules\Support\Enums\RetrievalStatus;
use Modules\Support\Exceptions\HelpArticleSearchUnavailableException;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\HelpArticles\TurnsMerge;
use Modules\Support\Prompts\HelpArticlesBlock;
use Modules\Users\Enums\Channel;

/**
 * Retrieves the text of the help articles for one question, before the prompt (ADR 0034): the best chunks for the
 * reader, in a count and a size that the prompt can hold (ADR 0037). The model does not decide to search, and it does
 * not write the query: code searches with the text of the user, for each question.
 *
 * - The search is SearchHelpArticleChunks, with the channel of the request. So the access rule of the search is the
 *   access rule of the prompt: a chunk of an admin policy never enters the prompt of a rider, also when it is the
 *   nearest text.
 * - The limit is `support.articles.context.limit` chunks. Each chunk in the prompt costs tokens in each step of the
 *   turn. With a limit of 0, or with the mode `tool` (RetrievalMode, ADR 0046), the block is off, and no request is made.
 * - The block has a maximum of estimated tokens, `support.articles.context.max_tokens`. The chunks go in whole, the
 *   nearest first. A chunk that does not fit is left out and counted, and the next chunk gets its chance. A chunk is
 *   never cut.
 * - A failed search does not stop the question. The assistant can still read trips and payments with its tools.
 *   The result has no chunk and the status Unavailable, and a warning is in the log.
 * - When the embedding provider failed and the keyword search found chunks, the status is KeywordsOnly (ADR 0050). The
 *   prompt says it, because a chunk with a word of the question can be of a different subject.
 * - A text below the minimum length of a search, such as "ok", makes no request. The length is the length of the
 *   text as the search embeds it (SearchHelpArticles::normalize()), so a text of spaces that cannot be seen
 *   makes no request too.
 *
 * The estimate of the tokens is the estimate of the context limit (ContextEstimate), with the ratio of a text. It
 * is above the real count, so a block at the maximum is below it in real tokens.
 *
 * The search tool of the assistant (FindHelpArticles, ADR 0042) calls this action too, with the query of the model
 * and its own limit. So a search of the model has the access rule, the minimum similarity, the maximum of tokens,
 * and the result of a failed search of the block. With a limit from the caller, the mode and the switch of the block
 * (`support.articles.context.limit` 0) do not apply.
 *
 * The text is the search question of the message (WriteSearchQuestion, ADR 0045). By default, it is the text of the
 * user. forQuestion() makes no search when the small model said that no help article can help.
 *
 * A message with two parts or three has one search for each of them (forParts(), DivideQuestion, ADR 0053). The lists take
 * turns in the block (TurnsMerge), so each part has its best chunk there. The block of a divided message has its own limit,
 * `support.articles.sub_questions.limit`, and the maximum of tokens of each block.
 *
 * The hypothetical answer of a message (WriteHypotheticalAnswer, ADR 0054) goes to the search only. The result does not have
 * it, so the block of the prompt cannot show it.
 *
 * Only the block of a message gets parent text (AddParentText, ADR 0055), in forQuestion(). A result of the search tool stays
 * in each later step, so it has the found chunks only. A divided message gets none too: its first chunk is the best one for
 * one part only.
 */
class RetrieveHelpArticles
{
    use AsFake,
        AsObject;

    /**
     * The block of a message, with its search question.
     */
    public function forQuestion(Channel $channel, SearchQuestionData $search): RetrievedHelpArticlesData
    {
        $started = hrtime(true);
        $block = match (true) {
            self::limit() === 0 => RetrievedHelpArticlesData::without(RetrievalStatus::Off),
            ! $search->needs_help_articles => RetrievedHelpArticlesData::without(RetrievalStatus::NotNeeded),
            $search->parts !== [] => $this->forParts($channel, $search->parts, $search->user_text ?? $search->text),
            default => AddParentText::make()->handle($channel, $this->handle($channel, $search->text, userText: $search->user_text, hypotheticalAnswer: $search->hypothetical_answer)),
        };
        $block->duration_ms = intdiv((int) (hrtime(true) - $started), 1_000_000);

        return $block;
    }

    /**
     * The block of a divided message. A part gives as many chunks as a message with one part at most, so a part with no
     * article does not fill the block with chunks of the other one.
     *
     * @param  non-empty-list<string>  $parts
     */
    private function forParts(Channel $channel, array $parts, string $userText): RetrievedHelpArticlesData
    {
        $limit = max(1, (int) config('support.articles.sub_questions.limit'));

        $results = SearchHelpArticleChunks::make()->forParts($channel, array_map(fn (string $part): HelpArticleSearchData => HelpArticleSearchData::fromArray([
            'question' => $part,
            'user_text' => $userText,
            'limit' => min($limit, self::limit()),
        ]), $parts));

        $found = array_filter($results, fn (?HelpArticleChunkSearchResultData $result): bool => $result !== null);

        if (count($found) < count($parts)) {
            Log::warning('The retrieval of help articles failed for a part of a message.', ['channel' => $channel->value, 'parts' => count($parts), 'failed' => count($parts) - count($found)]);
        }

        if ($found === []) {
            return RetrievedHelpArticlesData::without(RetrievalStatus::Unavailable);
        }

        $key = fn (FoundHelpArticleChunkData $chunk): string => $chunk->chunk->help_article_id.'#'.$chunk->chunk->position;
        $byKey = [];

        foreach ($found as $result) {
            foreach ($result->chunks as $chunk) {
                $byKey[$key($chunk)] ??= $chunk;
            }
        }

        $merged = TurnsMerge::merge(array_values(array_map(fn (HelpArticleChunkSearchResultData $result): array => array_map($key, $result->chunks), $found)));

        return RetrievedHelpArticlesData::fromArray([
            ...self::fitted(array_map(fn (string $id): FoundHelpArticleChunkData => $byKey[$id], $merged), $limit),
            'status' => array_any($found, fn (HelpArticleChunkSearchResultData $result): bool => $result->origin === ChunkSearchOrigin::Keyword) ? RetrievalStatus::KeywordsOnly : RetrievalStatus::Completed,
            'rerank_failed' => array_any($found, fn (HelpArticleChunkSearchResultData $result): bool => $result->rerank_failed),
            'rerank_tokens' => array_sum(array_map(fn (HelpArticleChunkSearchResultData $result): int => $result->rerank_tokens, $found)),
            'empty_parts' => array_values(array_filter($parts, fn (int $index): bool => isset($found[$index]) && $found[$index]->chunks === [], ARRAY_FILTER_USE_KEY)),
            'failed_parts' => array_values(array_diff_key($parts, $found)),
        ]);
    }

    /**
     * @param  ?int  $limit  the most chunks; null for the limit of the block
     * @param  ?string  $userText  the words of the user, when the text is a different one
     * @param  ?string  $hypotheticalAnswer  the text whose vector the first stage can use (HydeMode)
     */
    public function handle(Channel $channel, string $text, ?int $limit = null, ?string $userText = null, ?string $hypotheticalAnswer = null): RetrievedHelpArticlesData
    {
        $limit = max(0, $limit ?? self::limit());

        if ($limit === 0) {
            return RetrievedHelpArticlesData::without(RetrievalStatus::Off);
        }

        $text = trim($text);

        if (! self::isLongEnough($text)) {
            return RetrievedHelpArticlesData::without(RetrievalStatus::Completed);
        }

        try {
            $found = SearchHelpArticleChunks::make()->handle($channel, HelpArticleSearchData::fromArray(['question' => $text, 'user_text' => $userText, 'hypothetical_answer' => $hypotheticalAnswer, 'limit' => $limit]));
        } catch (HelpArticleSearchUnavailableException $exception) {
            Log::warning('The retrieval of help articles failed. The question continues with no articles.', [
                'channel' => $channel->value,
                'exception' => ($exception->getPrevious() ?? $exception)::class,
            ]);

            return RetrievedHelpArticlesData::without(RetrievalStatus::Unavailable);
        }

        return RetrievedHelpArticlesData::fromArray([
            ...self::fitted($found->chunks, $limit),
            'status' => $found->origin === ChunkSearchOrigin::Keyword ? RetrievalStatus::KeywordsOnly : RetrievalStatus::Completed,
            'rerank_failed' => $found->rerank_failed,
            'rerank_tokens' => $found->rerank_tokens,
        ]);
    }

    /**
     * The chunks that go in the block: whole, the best first, up to the limit and to the maximum of tokens.
     *
     * @param  list<FoundHelpArticleChunkData>  $found
     * @return array{chunks: list<FoundHelpArticleChunkData>, not_fit: int, estimated_tokens: int}
     */
    private static function fitted(array $found, int $limit): array
    {
        $chunks = [];
        $tokens = 0;
        $notFit = 0;

        foreach ($found as $chunk) {
            if (count($chunks) === $limit) {
                break;
            }

            $size = self::estimatedTokens([...$chunks, $chunk]);

            if ($size > self::maxTokens()) {
                $notFit++;

                continue;
            }

            $chunks[] = $chunk;
            $tokens = $size;
        }

        return ['chunks' => $chunks, 'not_fit' => $notFit, 'estimated_tokens' => $tokens];
    }

    /**
     * True when the text has the minimum length of a search, as the search embeds it.
     */
    public static function isLongEnough(string $text): bool
    {
        return mb_strlen(SearchHelpArticles::normalize(trim($text))) >= (int) config('support.articles.search.min_question_length');
    }

    /**
     * The most chunks of one block. 0: the block is off, by its limit or by the retrieval mode.
     */
    public static function limit(): int
    {
        return RetrievalMode::configured()->hasBlock() ? max(0, (int) config('support.articles.context.limit')) : 0;
    }

    /**
     * The most estimated tokens of the chunks of one block, with the tags of their articles.
     */
    public static function maxTokens(): int
    {
        return (int) config('support.articles.context.max_tokens');
    }

    /**
     * The estimated tokens that the help articles of a turn can have at most. It is the space that an estimate reserves
     * before the question is known (ContextLimit::estimateBeforeQuestion()). It follows the retrieval mode (ADR 0046):
     *
     * - `block`: the maximum of the block. Nothing can add an article later.
     * - `tool` and `block_and_tool`: the budget of the turn (TurnChunks, ADR 0043). The searches can fill it with no block.
     *
     * 0 when a mode with a block has the limit 0: the retrieval is off.
     */
    public static function reservedTokens(): int
    {
        $mode = RetrievalMode::configured();

        return match (true) {
            $mode->hasBlock() && self::limit() === 0 => 0,
            $mode->hasTool() => TurnChunks::maxTokens(),
            default => min(self::maxTokens(), TurnChunks::maxTokens()),
        };
    }

    /**
     * The estimated tokens of these chunks in the block, with the tags of their articles. Two chunks of one article
     * share one pair of tags, so the size of a block is not the sum of the sizes of its chunks.
     *
     * @param  list<FoundHelpArticleChunkData>  $chunks
     */
    public static function estimatedTokens(array $chunks): int
    {
        return ContextEstimate::tokens(new ContextSizes(userMessages: mb_strlen(HelpArticlesBlock::articles($chunks))));
    }
}
