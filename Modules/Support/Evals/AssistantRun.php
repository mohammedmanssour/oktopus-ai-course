<?php

namespace Modules\Support\Evals;

use Carbon\CarbonImmutable;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use LogicException;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\DivideQuestion;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Actions\StreamAnswer;
use Modules\Support\Actions\WriteHypotheticalAnswer;
use Modules\Support\Actions\WriteSearchQuestion;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\RetrievedHelpArticlesData;
use Modules\Support\Data\SearchQuestionData;
use Modules\Support\HelpArticles\TurnChunks;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use Throwable;

/**
 * One question of an eval case through the path of the chat: the state of the user (ReadUserState), the search question
 * (WriteSearchQuestion, with no turn before it), its sub-questions (DivideQuestion), its hypothetical answer
 * (WriteHypotheticalAnswer), the help articles of the question (RetrieveHelpArticles), the prompt (QuestionPrompt), and the answer as a stream (StreamAnswer). The evals `assistant` and
 * `answers` both run their cases with it, so they measure the same prompt as the chat route.
 *
 * It does not call PrepareQuestion or StreamQuestion: it records no token usage for the user, and the daily budget
 * does not stop a run. Each question makes one request to the embedding provider, and a repeated run reads the cache.
 * The cost of a run does not count these requests: one costs less than $0.000001.
 *
 * The answer has the sources for the reader of the channel (ADR 0035), from the help articles of its prompt (ADR
 * 0041) and of the searches of the model (ADR 0042): its text has no marker, as the user sees it. `turn` has the
 * chunks of the run, so an eval can store the articles that the searches found. A timeout or an error of the AI provider is a result with the error. Each other exception goes to the caller.
 */
final readonly class AssistantRun
{
    private function __construct(
        public ?AnswerData $answer,
        public ?RetrievedHelpArticlesData $articles,
        public ?TurnChunks $turn,
        public ?int $firstTextMs,
        public ?string $error,
        public ?SearchQuestionData $search = null,
    ) {}

    /**
     * @throws Throwable when the run fails for a reason that is not an error of the AI provider
     */
    public static function of(User $user, Channel $channel, string $question, CarbonImmutable $askedAt, ?Trip $trip, ?string $model): self
    {
        $state = ReadUserState::make()->handle($user, $channel);

        $started = hrtime(true);
        $firstTextMs = null;

        try {
            $search = WriteHypotheticalAnswer::make()->handle(DivideQuestion::make()->handle(WriteSearchQuestion::make()->handle($question)), $channel);
            $articles = RetrieveHelpArticles::make()->forQuestion($channel, $search);
            $turn = TurnChunks::ofRetrieved($articles);
            $stream = StreamAnswer::make()
                ->usingModel($model)
                ->actingFor($user)
                ->onChannel($channel)
                ->withTurn($turn)
                ->handle(QuestionPrompt::for($question, $askedAt, $state, $trip, $channel, $articles));

            foreach ($stream as $event) {
                if ($firstTextMs === null && $event instanceof TextDelta) {
                    $firstTextMs = intdiv(hrtime(true) - $started, 1_000_000);
                }
            }
        } catch (Throwable $exception) {
            $error = AnswerQuestion::providerError($exception);

            if (! $error instanceof AiProviderTimeoutException && ! $error instanceof AiProviderUnavailableException) {
                throw $exception;
            }

            return new self(null, null, null, null, $error->getMessage());
        }

        return new self(self::answerOf($stream, $channel, $turn), $articles, $turn, $firstTextMs, null, $search);
    }

    /**
     * The answer of a stream that was read to its end. then() on such a stream runs at once, with the whole run.
     */
    private static function answerOf(StreamableAgentResponse $stream, Channel $channel, TurnChunks $turn): AnswerData
    {
        $answer = null;

        $stream->then(function (StreamedAgentResponse $response) use (&$answer, $channel, $turn): void {
            $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps, $channel, $turn->articles());
        });

        if (! $answer instanceof AnswerData) {
            throw new LogicException('The stream was not read to its end.');
        }

        return $answer;
    }
}
