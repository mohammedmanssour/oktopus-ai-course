<?php

namespace Modules\Support\Evals;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Laravel\Ai\Ai;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use LogicException;
use Modules\Ai\Evals\AgentEval;
use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Output;
use Modules\Ai\Evals\Scorers\AtMost;
use Modules\Ai\Evals\Scorers\ContainsAll;
use Modules\Ai\Evals\Scorers\ContainsNone;
use Modules\Ai\Evals\Scorers\Equals;
use Modules\Ai\Evals\Scorers\ExactMatch;
use Modules\Ai\Evals\Scorers\MaxWords;
use Modules\Ai\Evals\Scorers\PlainText;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\DatasetNotValidException;
use Modules\Support\Actions\AnswerQuestion;
use Modules\Support\Actions\ReadUserState;
use Modules\Support\Actions\RetrieveHelpArticles;
use Modules\Support\Actions\StreamAnswer;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;
use Modules\Support\Data\ToolCallData;
use Modules\Support\Prompts\QuestionPrompt;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use Throwable;

/**
 * Measures SupportAgent with its tools, as the chat of the user app and of the driver app runs it: which tools the
 * model called, the arguments it sent, the facts in its answer, and the steps it took. Each case is a question of a
 * demo user in one app, with the trip the user attached when there is one. The app of the case selects the tool set
 * of a direct answer (ToolSet, ADR 0020) and the trips that the user can attach: a case from the driver app runs
 * with the tools of a driver, and attaches a trip that the user drove.
 *
 * The eval reads the user and the trip from the database, as AskQuestion does, so it runs only with the demo
 * data (`php artisan db:seed`). The ids of trips are never in the dataset: a case names a trip by its request
 * time, and the eval finds it among the trips of the user. A question that names the id of a trip, also a trip
 * of another user, has the placeholder `{trip_id}`, and the eval writes the id of that trip in its place.
 *
 * The eval reads the answer as a stream, through StreamAnswer, as the chat route does. It records the time to the
 * first text of each case, and the runner records the time of the whole case. It does not call PrepareQuestion or
 * StreamQuestion: it records no token usage for the user, and the daily budget does not stop a run. It reads the
 * state of the user (ReadUserState) as PrepareQuestion does, so the prompt has the user data block of the chat. It
 * retrieves the help articles of the question (RetrieveHelpArticles) as PrepareQuestion does, so the prompt has the
 * articles of the chat: each case makes one request to the embedding provider, and a repeated run reads the cache.
 * The cost of a run does not count these requests: one costs less than $0.000001.
 *
 * Each case has the moment of its question, `asked_at`, with its offset from UTC. The prompt gives the model that
 * moment in the time zone of the user, as PrepareQuestion gives the moment of a real question. Without a fixed
 * moment, a question about "last month" has a different correct answer each month, and the case fails for a
 * reason that is not in the agent.
 *
 * Each scorer is code. A scorer of the facts compares strings, as the apps show them: `100.90`. `is_complete` is
 * the flag that the app of the rider reads: false when the answer stopped at a limit. `plain_text` and `max_words`
 * are two rules of the format that code can read: the apps show markdown as it is, and a person on a phone reads
 * the first lines. No scorer reads the tone or the language of the answer. Module 24 adds a judge for that.
 */
final class AssistantEval implements AgentEval
{
    public const string DatasetPath = 'resources/evals/assistant.json';

    /** The `trip_id` that means: the id of the trip that the case attaches. */
    public const string AttachedTrip = 'attached';

    /** The `trip_id` that means: the id of the trip that the question names with `{trip_id}`. */
    public const string NamedTrip = 'named';

    /** The placeholder in a question for the id of the trip that the case names. */
    public const string TripIdPlaceholder = '{trip_id}';

    public static function name(): string
    {
        return 'assistant';
    }

    public function dataset(): Dataset
    {
        return Dataset::fromFile(module_path('Support', self::DatasetPath));
    }

    /**
     * The version of the instructions of a direct answer in the user app: the combination of most cases. A case from
     * the driver app runs with the instructions of the driver app, and its answer row names its run, whose steps
     * name the channel (ADR 0021).
     */
    public function instructionsVersion(): string
    {
        return (new SupportAgent)->instructionsVersion();
    }

    /**
     * Without a model, the eval uses the default model of the AI provider, as the questions route does.
     */
    public function model(?string $model): string
    {
        return $model ?? Ai::textProvider()->defaultTextModel();
    }

    /**
     * @throws DatasetNotValidException when the demo user, the attached trip, or the named trip of the case is not in the database
     */
    public function task(EvalCase $case, ?string $model): Output
    {
        $user = self::user($case);
        $channel = self::channel($case);
        $trip = self::trip($case, $user);
        $namedTrip = self::namedTrip($case);
        $askedAt = self::askedAt($case, $user);
        $state = ReadUserState::make()->handle($user, $channel);
        $question = self::question($case, $namedTrip);

        $started = hrtime(true);
        $firstTextMs = null;

        try {
            $articles = RetrieveHelpArticles::make()->handle($channel, $question);
            $stream = StreamAnswer::make()
                ->usingModel($model)
                ->actingFor($user)
                ->onChannel($channel)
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

            return Output::error($error->getMessage());
        }

        $answer = self::answerOf($stream);

        return Output::of(
            self::value($answer, $trip, $namedTrip, $channel),
            $answer->meta->input_tokens,
            $answer->meta->output_tokens,
            firstTextMs: $firstTextMs,
            invocationId: $answer->meta->invocation_id,
            steps: $answer->meta->steps,
            cacheReadTokens: $answer->meta->cache_read_tokens,
            cacheWriteTokens: $answer->meta->cache_write_tokens,
        );
    }

    /**
     * The tools compare as a list in any order, and the trip id has one correct value. The two scorers of the
     * facts read the text of the answer. The steps have a limit, and not one correct number. The flag of a
     * complete answer has one correct value. The two scorers of the format read the text of the answer also.
     */
    public function scorers(): array
    {
        return [
            Equals::field('tools'),
            ExactMatch::field('trip_id'),
            ContainsAll::field('answer_has')->in('text'),
            ContainsNone::field('answer_lacks')->in('text'),
            AtMost::field('steps'),
            ExactMatch::field('is_complete'),
            PlainText::field('plain_text')->in('text'),
            MaxWords::field('max_words')->in('text'),
        ];
    }

    /**
     * The answer of a stream that was read to its end. then() on such a stream runs at once, with the whole run.
     */
    private static function answerOf(StreamableAgentResponse $stream): AnswerData
    {
        $answer = null;

        $stream->then(function (StreamedAgentResponse $response) use (&$answer): void {
            $answer = AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps);
        });

        if (! $answer instanceof AnswerData) {
            throw new LogicException('The stream was not read to its end.');
        }

        return $answer;
    }

    /**
     * The app of the case: the user app or the driver app. The admin panel has no chat.
     *
     * @throws DatasetNotValidException when the case names no app with a chat
     */
    public static function channel(EvalCase $case): Channel
    {
        $channel = Channel::tryFrom((string) ($case->input['channel'] ?? ''));

        if (! in_array($channel, [Channel::UserApp, Channel::DriverApp], true)) {
            throw new DatasetNotValidException("The case {$case->id} is not from the user app or the driver app. Only these apps have a chat.");
        }

        return $channel;
    }

    /**
     * The demo user of the case.
     */
    public static function user(EvalCase $case): User
    {
        self::channel($case);

        $email = (string) ($case->input['user'] ?? '');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            throw new DatasetNotValidException("The case {$case->id} names the user {$email}, who is not in the database. Run php artisan db:seed first.");
        }

        return $user;
    }

    /**
     * The moment of the question of the case, in the time zone of the user.
     *
     * @throws DatasetNotValidException when the case has no `asked_at`, or a value that is not a date and a time with an offset
     */
    public static function askedAt(EvalCase $case, User $user): CarbonImmutable
    {
        $askedAt = $case->input['asked_at'] ?? null;

        try {
            $moment = is_string($askedAt) ? CarbonImmutable::createFromFormat(DATE_ATOM, $askedAt) : null;
        } catch (InvalidFormatException) {
            $moment = null;
        }

        if (! $moment instanceof CarbonImmutable) {
            throw new DatasetNotValidException("The case {$case->id} has no asked_at in the form 2026-12-01T10:00:00+04:00. Give each case the moment of its question.");
        }

        return $moment->setTimezone($user->getTimezone());
    }

    /**
     * The trip that the case attaches, by its request time among the trips of the user in the app of the case: the
     * trips that the user requested, or the trips that the user drove. Null when the case attaches none.
     */
    public static function trip(EvalCase $case, User $user): ?Trip
    {
        $requestedAt = $case->input['trip_requested_at'] ?? null;

        if ($requestedAt === null) {
            return null;
        }

        $trips = self::channel($case) === Channel::DriverApp ? $user->drivenTrips() : $user->trips();
        $trip = $trips->where('created_at', (string) $requestedAt)->first();

        if ($trip === null) {
            throw new DatasetNotValidException("The case {$case->id} attaches a trip of {$user->email} in the app {$case->input['channel']} requested at {$requestedAt}, which is not in the database. Run php artisan db:seed first.");
        }

        return $trip;
    }

    /**
     * The trip that the question names with `{trip_id}`, by the email of its rider and its request time; null
     * when the case names none. The rider can be another user than the user of the case: the case then checks
     * that the answer has no fact of that trip.
     */
    public static function namedTrip(EvalCase $case): ?Trip
    {
        $named = $case->input['names_trip'] ?? null;

        if ($named === null) {
            return null;
        }

        $email = (string) ($named['user'] ?? '');
        $requestedAt = (string) ($named['trip_requested_at'] ?? '');
        $trip = User::query()->where('email', $email)->first()?->trips()->where('created_at', $requestedAt)->first();

        if ($trip === null) {
            throw new DatasetNotValidException("The case {$case->id} names a trip of {$email} requested at {$requestedAt}, which is not in the database. Run php artisan db:seed first.");
        }

        return $trip;
    }

    /**
     * The question of the case, with the id of the named trip in the place of `{trip_id}`.
     */
    public static function question(EvalCase $case, ?Trip $namedTrip): string
    {
        $question = (string) $case->input['question'];

        return $namedTrip === null ? $question : str_replace(self::TripIdPlaceholder, (string) $namedTrip->id, $question);
    }

    /**
     * The names of the tools the model called, each one time, in the order of the first call.
     *
     * @return list<string>
     */
    private static function toolNames(AnswerData $answer): array
    {
        return array_values(array_unique(array_map(fn (ToolCallData $toolCall): string => $toolCall->name, $answer->tool_calls)));
    }

    /**
     * The trip id of the first call of the tool that reads one trip in the app of the case: LookupTrip or
     * LookupDrivenTrip. Null when the model did not call it.
     */
    private static function lookedUpTripId(AnswerData $answer, Channel $channel): ?int
    {
        foreach ($answer->tool_calls as $toolCall) {
            if ($toolCall->name === QuestionPrompt::tripTool($channel)) {
                return isset($toolCall->arguments['trip_id']) ? (int) $toolCall->arguments['trip_id'] : null;
            }
        }

        return null;
    }

    /**
     * What the model did, as the run stores it: the text, each tool call with its arguments, the steps, and
     * whether the answer is complete. Two keys are for the scorers, in the form of the dataset: the names of the
     * tools, and the trip id of the call of the tool that reads one trip. The trip id is `attached` when it is the
     * id of the trip that the case attaches, and `named` when it is the id of the trip that the question names,
     * because the ids of trips are never in the dataset.
     *
     * @return array<string, mixed>
     */
    private static function value(AnswerData $answer, ?Trip $trip, ?Trip $namedTrip, Channel $channel): array
    {
        $tripId = self::lookedUpTripId($answer, $channel);

        return [
            'text' => $answer->text,
            'tool_calls' => array_map(fn (ToolCallData $toolCall): array => $toolCall->toArray(), $answer->tool_calls),
            'steps' => $answer->meta->steps,
            'is_complete' => $answer->meta->is_complete,
            'tools' => self::toolNames($answer),
            'trip_id' => match (true) {
                $tripId === null => null,
                $tripId === $trip?->id => self::AttachedTrip,
                $tripId === $namedTrip?->id => self::NamedTrip,
                default => $tripId,
            },
        ];
    }
}
