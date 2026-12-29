<?php

namespace Modules\Support\Evals;

use Laravel\Ai\Ai;
use Modules\Ai\Enums\ModelKind;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\AtMost;
use Modules\Ai\Evals\Scorers\ContainsAll;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;
use Modules\Ai\Evals\Scorers\IncludesOneOf;
use Modules\Ai\Evals\Scorers\IsEmpty;
use Modules\Ai\Evals\Scorers\MaxWords;
use Modules\Ai\Evals\Scorers\PlainText;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\Data\ToolCallData;
use Modules\Support\Enums\ChunkOrder;
use Modules\Support\Enums\RetrievalMode;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Tools\FindHelpArticles;

/**
 * Measures the answers from the help articles (ADR 0035): does the answer name a source, does each named source exist
 * for the reader, and is the source the article that answers the question. Each case is a question of a demo user in
 * one app, as a case of the eval `assistant` is, and it runs through the path of the chat (AssistantRun): the help
 * articles of the question are in the prompt, and the answer has its sources for the reader of the app.
 *
 * The fields:
 *
 * - `refuses`: true when the answer must be a refusal, with the marker `[NO_ANSWER]` (ADR 0041): no help article
 *   answers the question. False when the answer must not be one. So the field counts the two errors of the refusal
 *   rule: an answer that must be a refusal, and a refusal that must be an answer.
 * - `names_source`: true when the answer must name a source, false when it must name none, such as for a question
 *   about the trips of the user only, and for a refusal. The check reads each slug that a source line names, also a
 *   slug that the app does not show.
 * - `source_exists`: each slug that the answer names is a help article that the reader can open.
 * - `sources_retrieved`: each slug that the answer names, and that the reader can open, is an article of the block of
 *   the case.
 * - `source`: the accepted articles. The case passes when the answer names one of them or more. A question that two
 *   articles answer accepts the two.
 * - `source_parts`: for a message with two parts or more (ADR 0053), the answer names a source for each part that an article
 *   answers. The parts come from the question set. Two parts with one article have one source, so for them the field does
 *   not show a missing part. A person must read the answer.
 * - `answer_has`, `plain_text`, `max_words`, and `steps` are the scorers of the eval `assistant`.
 * - `searches`: the most calls of the search tool of the help articles (FindHelpArticles, ADR 0042) in the run of the
 *   case. 0 for a question about the trips of the user only: a search is one more step, and each step costs.
 *
 * A case with a `question_id` reads its question from the question set of the eval `retrieval`: the text, the app, the
 * group, and the accepted articles, which become the field `source`. So one question has one text and one label, in
 * one file, and the two evals measure the same question. A question of the groups `none` and `off` accepts no article:
 * its case expects `names_source` false. A case of the group `none` also expects `refuses` true and a maximum of 60
 * words: a refusal is one short sentence. A case whose question is about the trips of the user only has its own
 * `channel`, `question`, and `group`.
 *
 * A case of the group `data` also has its own question. The words of its question do not name its subject: the
 * subject is in a trip of the demo user, and only a tool result gives it. One help article gives the rule for that
 * subject, and the case has it in `source`. The search before the prompt uses the words of the question, so it does
 * not find that article.
 *
 * The run stores the slugs of the block of each case next to the sources, and the slugs of the articles that the
 * searches of the model found. So a failure shows its cause: no search found the article, or the model got it and did
 * not name it. It also stores the chunks of the turn with their place (TurnChunks::places()), their estimated tokens,
 * the count of the chunks that a search found again, and the count of the chunks above the budget (ADR 0043).
 *
 * Each scorer is code. No scorer reads whether the answer agrees with its article: Module 24 adds a judge for that.
 */
final class AnswersEval implements AgentEval
{
    public const string DatasetPath = 'resources/evals/answers.json';

    /** The name of the search tool of the help articles, as a tool call names it. */
    public const string SearchTool = 'FindHelpArticles';

    public static function name(): string
    {
        return 'answers';
    }

    /**
     * The cases of answers.json, each with its question from the question set. The version covers the two files.
     *
     * @throws DatasetNotValidException when a case reads a question that is not in the question set
     */
    public function dataset(): Dataset
    {
        $questions = (new RetrievalEval)->dataset();
        $byId = [];

        foreach ($questions->cases as $question) {
            $byId[$question->id] = $question;
        }

        return Dataset::fromFile(module_path('Support', self::DatasetPath))->joinedWith($questions, function (EvalCase $case) use ($byId): EvalCase {
            $id = $case->input['question_id'] ?? null;

            if ($id === null) {
                return $case;
            }

            $question = $byId[$id] ?? throw new DatasetNotValidException("The case {$case->id} reads the question {$id}, which is not in the question set.");
            $accepted = RetrievalEval::accepted($question);
            $expected = $accepted === [] ? $case->expected : [...$case->expected, 'source' => $accepted];

            if ($case->hasExpectedValueFor('source_parts')) {
                $expected['source_parts'] = array_values(array_filter(array_column(RetrievalEval::parts($question), 'articles')));
            }

            return new EvalCase(
                $case->id,
                $case->source,
                [...$case->input, 'channel' => $question->input['channel'], 'question' => RetrievalEval::question($question)],
                $expected,
                $case->note,
                $question->group,
            );
        });
    }

    public function modelKind(): ModelKind
    {
        return ModelKind::Text;
    }

    /**
     * The version of what made the answers: the instructions of a direct answer in the user app, and the settings of
     * the chunks of a turn (ADR 0043). A different number or order of the chunks gives different answers from the same
     * instructions, so two runs of two settings have two versions.
     */
    public function instructionsVersion(): string
    {
        return substr(hash('sha256', json_encode([
            'instructions' => (new SupportAgent)->instructionsVersion(),
            ...self::settings(),
        ], JSON_THROW_ON_ERROR)), 0, 8);
    }

    /**
     * The settings of the chunks of a turn: the retrieval mode, the block, the search tool, and the budget of the two.
     *
     * @return array<string, bool|float|int|string>
     */
    public static function settings(): array
    {
        return [
            'mode' => RetrievalMode::configured()->value,
            'min_similarity' => (float) config('support.articles.search.min_similarity'),
            ...RetrievalEval::searchModeSettings(),
            ...RetrievalEval::rerankSettings(),
            ...RetrievalEval::subQuestionSettings(),
            ...RetrievalEval::hydeSettings(),
            ...RetrievalEval::parentTextSettings(),
            'order' => ChunkOrder::configured()->value,
            'block_limit' => RetrieveHelpArticles::limit(),
            'block_max_tokens' => RetrieveHelpArticles::maxTokens(),
            'tool_limit' => FindHelpArticles::limit(),
            'tool_max_searches' => FindHelpArticles::maxSearches(),
            'turn_max_chunks' => TurnChunks::maxChunks(),
            'turn_max_tokens' => TurnChunks::maxTokens(),
        ];
    }

    /**
     * Without a model, the eval uses the default model of the AI provider, as the questions route does.
     */
    public function model(?string $model): string
    {
        return $model ?? Ai::textProvider()->defaultTextModel();
    }

    /**
     * @throws DatasetNotValidException when the demo user or the attached trip of the case is not in the database
     */
    public function task(EvalCase $case, ?string $model): Output
    {
        $user = AssistantEval::user($case);
        $channel = AssistantEval::channel($case);
        $trip = AssistantEval::trip($case, $user);

        $run = AssistantRun::of($user, $channel, (string) $case->input['question'], AssistantEval::askedAt($case, $user), $trip, $model);

        if ($run->answer === null || $run->articles === null || $run->turn === null) {
            return Output::error((string) $run->error);
        }

        $answer = $run->answer;

        return Output::of(
            self::value($case, $answer, $run->articles, $run->turn, $run->search),
            $answer->meta->input_tokens,
            $answer->meta->output_tokens,
            firstTextMs: $run->firstTextMs,
            invocationId: $answer->meta->invocation_id,
            steps: $answer->meta->steps,
            cacheReadTokens: $answer->meta->cache_read_tokens,
            cacheWriteTokens: $answer->meta->cache_write_tokens,
        );
    }

    /**
     * The flag of a refusal and the flag of a named source have one correct value. The unknown slugs and the
     * unretrieved slugs must be an empty list. The sources must have one of the accepted articles or more. The parts
     * with a source must equal the parts of the message that an article answers. The other
     * scorers are the scorers of the eval `assistant`: three read the text of the answer, and the steps have a limit.
     * The searches have a limit also.
     */
    public function scorers(): array
    {
        return [
            ExactMatch::field('refuses')->in('no_answer'),
            ExactMatch::field('names_source'),
            IsEmpty::field('source_exists')->in('unknown_sources'),
            IsEmpty::field('sources_retrieved')->in('unretrieved_sources'),
            IncludesOneOf::field('source')->in('sources'),
            Equals::field('source_parts'),
            ContainsAll::field('answer_has')->in('text'),
            PlainText::field('plain_text')->in('text'),
            MaxWords::field('max_words')->in('text'),
            AtMost::field('steps'),
            AtMost::field('searches'),
        ];
    }

    /**
     * What the model did, as the run stores it: the text without the markers, whether it is a refusal, the sources
     * that the app shows, each slug that the answer names, the unknown and the unretrieved slugs, the slugs of the
     * block, the tool calls, the steps, the count of the searches, the slugs of the articles that the searches found,
     * the chunks of the turn by their place, the settings of the chunks, the parts of the message with the
     * sub-question step on, and the hypothetical answer with HyDE on. The last keys are for the scorers, in the form of the dataset: `names_source` is true when
     * the answer names a source, also a source that the app does not show, and `source_parts` is in sourceParts().
     *
     * @return array<string, mixed>
     */
    private static function value(EvalCase $case, AnswerData $answer, RetrievedHelpArticlesData $articles, TurnChunks $turn, ?SearchQuestionData $search): array
    {
        return [
            'text' => $answer->text,
            'no_answer' => $answer->no_answer,
            'sources' => $answer->sourceSlugs(),
            'named_sources' => $answer->named_sources,
            'unknown_sources' => $answer->unknown_sources,
            'unretrieved_sources' => $answer->unretrieved_sources,
            'help_articles' => $articles->slugs(),
            'retrieval' => $articles->status->value,
            'retrieval_ms' => $articles->duration_ms,
            ...($articles->rerank_failed ? ['rerank_failed' => true] : []),
            'tool_calls' => array_map(fn (ToolCallData $toolCall): array => $toolCall->toArray(), $answer->tool_calls),
            'steps' => $answer->meta->steps,
            'searches' => self::searches($answer),
            'found_articles' => $turn->foundSlugs(),
            'chunks' => $turn->places(),
            'chunk_tokens' => $turn->tokens(),
            'repeated_chunks' => $turn->repeated(),
            'left_out_chunks' => $turn->leftOut(),
            'settings' => self::settings(),
            ...RetrievalEval::division($search),
            ...RetrievalEval::hyde($search),
            'step_ms' => $search->step_ms ?? [],
            'names_source' => $answer->named_sources !== [],
            ...self::sourceParts($case, $answer),
        ];
    }

    /**
     * The key `source_parts` of the output, or no key when the case does not score the field. Its value is the parts
     * of the message for which the answer names a source, so a failure shows which part has no source. A part is the
     * list of its accepted articles.
     *
     * @return array{source_parts?: list<list<string>>}
     */
    private static function sourceParts(EvalCase $case, AnswerData $answer): array
    {
        if (! $case->hasExpectedValueFor('source_parts')) {
            return [];
        }

        return ['source_parts' => array_values(array_filter(
            $case->expected['source_parts'],
            fn (array $articles): bool => array_intersect($articles, $answer->sourceSlugs()) !== [],
        ))];
    }

    /**
     * The calls of the search tool of the help articles in the run of an answer.
     */
    public static function searches(AnswerData $answer): int
    {
        return count(array_filter($answer->tool_calls, fn (ToolCallData $toolCall): bool => $toolCall->name === self::SearchTool));
    }
}
