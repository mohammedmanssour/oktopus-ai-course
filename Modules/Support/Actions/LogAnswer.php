<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Users\Models\User;

/**
 * Writes the log lines of one answer to a question of a user: the usage and the steps, a warning when the answer
 * reached the step limit, and each tool call with its arguments. The direct answer and the stream write the same
 * lines, so the team counts them in one place.
 *
 * The question and the text of the answer are not in the log: the log names the user, and the text of a rider
 * stays out. An answer at the step limit is a warning: a feature where many answers reach the limit needs a
 * better tool result, not a higher limit.
 *
 * With the help articles of the question (ADR 0034), the line of the answer names what the model read: the slugs of
 * the articles in the prompt, the similarity and the reranker score of the first one, the articles that did not fit the
 * maximum of the block, and how the retrieval ended. So one line answers the question "which articles did this answer
 * come from?", and a count of `unavailable` shows a search that fails. A slug is the name of a file, not text of a user.
 *
 * The line also has the sources of the answer (ADR 0035). A slug that the answer names and that no help article for
 * the reader has is a warning: the app shows no source for it, and a count of the warning shows a model that
 * invents sources. A slug of an article that the turn did not retrieve is a second warning (ADR 0041): the model
 * named an article whose text it did not get for this answer.
 *
 * `no_answer` is true for a refusal (ADR 0041). The lines with `no_answer` true are the questions that the help
 * articles do not answer: their count is a number of the product, and `help_articles` names the near articles of
 * each one. The text of the question is not here. For a stored conversation, `invocation_id` finds it.
 *
 * With the chunks of the turn (TurnChunks, ADR 0042), the line has `help_article_searches`, the count of the searches
 * of the model, and `help_articles_found`, the articles of their results. Each search is one more step, so the count
 * of the lines with a search is a number of the cost. The text of a query is not here: it can hold words of a trip.
 * `help_article_tokens` is the estimate of the chunks of the turn, `help_article_chunks_repeated` counts the chunks
 * that a search found again, and `help_article_chunks_left_out` counts the chunks above the budget of the turn (ADR
 * 0043). A count of the last one that grows shows a budget that is too small.
 *
 * `help_articles_search_question` names where the search question came from (SearchQuestionOrigin, ADR 0045), and not its
 * text. A count of `failed` shows a small model that is slow or not available. `help_articles_parts` is the count of the
 * parts of a divided message (DivideQuestion, ADR 0053), and 0 for one search. `help_articles_division_failed` is true when
 * the small model failed to divide the message. `help_articles_hyde` is true when the search used a hypothetical answer
 * (WriteHypotheticalAnswer, ADR 0054), and `help_articles_hyde_failed` is true when the small model failed to write it. The
 * text is not in the line: it is an invented rule. `help_articles_parent_chunks` is the count of the chunks of parent text in
 * the block (AddParentText, ADR 0055).
 *
 * `help_articles_ms` is the time of the block, and `help_articles_step_ms` has the time of each step with a small model that ran
 * before it (ADR 0056). The user waited for each of them before the first text. The two token counts are of these steps, and
 * they are not in the tokens of the answer.
 */
class LogAnswer
{
    use AsFake,
        AsObject;

    public function handle(User $user, AnswerData $answer, ?RetrievedHelpArticlesData $articles = null, ?TurnChunks $turn = null, ?SearchQuestionData $search = null): void
    {
        Log::info('The model answered a question.', [
            'user_id' => $user->id,
            ...$answer->meta->toArray(),
            ...($articles === null ? [] : [
                'help_articles' => $articles->slugs(),
                'help_articles_first_similarity' => $articles->firstSimilarity(),
                'help_articles_first_score' => $articles->firstScore(),
                'help_articles_not_fit' => $articles->not_fit,
                'help_articles_parent_chunks' => $articles->parentChunks(),
                'help_articles_retrieval' => $articles->status->value,
                'help_articles_ms' => $articles->duration_ms,
            ]),
            ...($search === null ? [] : [
                'help_articles_search_question' => $search->origin->value,
                'help_articles_parts' => count($search->parts),
                'help_articles_division_failed' => $search->division_failed,
                'help_articles_hyde' => $search->hypothetical_answer !== null,
                'help_articles_hyde_failed' => $search->hypothetical_answer_failed,
                'help_articles_step_ms' => $search->step_ms,
                'help_articles_step_input_tokens' => $search->input_tokens,
                'help_articles_step_output_tokens' => $search->output_tokens,
            ]),
            ...($turn === null ? [] : [
                'help_article_searches' => $turn->searches(),
                'help_articles_found' => $turn->foundSlugs(),
                'help_article_tokens' => $turn->tokens(),
                'help_article_chunks_repeated' => $turn->repeated(),
                'help_article_chunks_left_out' => $turn->leftOut(),
            ]),
            'sources' => $answer->sourceSlugs(),
            'no_answer' => $answer->no_answer,
        ]);

        if ($answer->unknown_sources !== []) {
            Log::warning('An answer named a help article that its reader cannot open.', [
                'user_id' => $user->id,
                'invocation_id' => $answer->meta->invocation_id,
                'unknown_sources' => $answer->unknown_sources,
            ]);
        }

        if ($answer->unretrieved_sources !== []) {
            Log::warning('An answer named a help article that its turn did not retrieve.', [
                'user_id' => $user->id,
                'invocation_id' => $answer->meta->invocation_id,
                'unretrieved_sources' => $answer->unretrieved_sources,
            ]);
        }

        if ($answer->meta->reached_step_limit) {
            Log::warning('An answer reached the step limit of the agent.', [
                'user_id' => $user->id,
                'steps' => $answer->meta->steps,
                'tool_calls' => $answer->meta->tool_calls,
                'input_tokens' => $answer->meta->input_tokens,
            ]);
        }

        foreach ($answer->tool_calls as $toolCall) {
            Log::info('The model called a tool.', ['user_id' => $user->id, ...$toolCall->toArray()]);
        }
    }
}
