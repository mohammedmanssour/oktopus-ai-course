<?php

namespace Modules\Support\Streaming;

use Closure;
use Generator;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Protocols\VercelDataProtocol;
use Modules\Support\Data\SourceData;
use ReflectionFunction;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The stream protocol of the chat route: the UI message stream of the Vercel AI SDK, with two things of Oktopus.
 *
 * The `finish` part has `messageMetadata`, and the protocol of the SDK puts the token usage there. Oktopus adds
 * `isComplete` and `tokensLeftToday`, the two values that the JSON route gives next to the text: the page shows an
 * answer at a limit as partial, and the user sees what is left of the daily token budget. It also adds
 * `conversation`: the share of the context limit that the context uses after the run (`contextShare`), and
 * `isAlmostFull`, true above the soft threshold (ContextLimit, ADR 0022). The page warns the user before the
 * conversation is full. And it adds `sources`: the help articles that the answer names and that the user can open,
 * each with its slug, its title, and its section (AnswerSources, ADR 0035), and `noAnswer`: true when the answer
 * is a refusal, so the page can show the way to a support request (ADR 0041). The text parts still have the markers
 * while the model writes them: the stream sends each part before the answer ends. Module 14 streams an answer with
 * its sources. StreamQuestion gives the values when the run ends, before the protocol writes the `finish` part. A stream
 * that fails has no `finish` part.
 *
 * The `start` part has `messageMetadata` with `conversationId`: the id of the stored conversation, which the server
 * made (ADR 0026). The client sends it with the next message. The `id` that `useChat` sends is not read.
 *
 * whenTheStreamEnds() runs a callback when the parts end, for each reason: the last part or an error. A client that
 * closed the connection no longer ends the parts (see below), but a process that stops still destroys the generator,
 * and PHP runs the `finally` of a generator when it is destroyed. StreamQuestion releases the lock of the
 * conversation there.
 *
 * A run completes after the client leaves (ADR 0028). The SDK stores a turn after the last event of the run, so a run
 * that stops with the connection loses the turn: the question, the paid steps, and the answer. Octane writes each
 * part of a generator and stops the generator when a write finds the connection closed. So response() gives Octane
 * a callback that is not a generator: it reads each part to the end, and writes a part only while the client is
 * connected. `ignore_user_abort(true)` keeps PHP from ending the request at a write to a closed connection, as it
 * does without Octane. The worker stays busy to the end of the run, as for a client that reads to the end. The step
 * limit, the context limit, and the daily token budget give the maximum cost of the run.
 *
 * Without `X-Accel-Buffering: no`, a proxy such as nginx can hold each part, and the client gets the whole stream
 * at the end of the run. The protocol of the SDK does not send the header.
 */
class SupportChatProtocol extends VercelDataProtocol
{
    /** @var array{isComplete: bool, tokensLeftToday: int, conversation: array{contextShare: float, isAlmostFull: bool}, sources: list<array{slug: string, title: string, section: ?array{heading: string, anchor: string}}>, noAnswer: bool}|array{} */
    private array $answerMetadata = [];

    private ?string $conversationId = null;

    /** @var list<Closure(): void> */
    private array $endCallbacks = [];

    /**
     * The id of the stored conversation, for the `start` part.
     */
    public function forConversation(string $conversationId): static
    {
        $this->conversationId = $conversationId;

        return $this;
    }

    /**
     * Runs the callback when the parts end, for each reason.
     *
     * @param  Closure(): void  $callback
     */
    public function whenTheStreamEnds(Closure $callback): static
    {
        $this->endCallbacks[] = $callback;

        return $this;
    }

    /**
     * The values of the run for the `finish` part. Call it in then() of the stream.
     *
     * @param  float  $contextShare  the share of the context limit that the context uses after the run
     * @param  list<SourceData>  $sources  the sources of the answer
     * @param  bool  $noAnswer  true when the answer is a refusal
     */
    public function finishWith(bool $isComplete, int $tokensLeftToday, float $contextShare, bool $isAlmostFull, array $sources = [], bool $noAnswer = false): void
    {
        $this->answerMetadata = [
            'isComplete' => $isComplete,
            'tokensLeftToday' => $tokensLeftToday,
            'conversation' => ['contextShare' => $contextShare, 'isAlmostFull' => $isAlmostFull],
            'sources' => array_map(fn (SourceData $source): array => $source->toResponse(), $sources),
            'noAnswer' => $noAnswer,
        ];
    }

    /**
     * The response of the SDK, with a callback that reads the run to its end, also after the client left.
     */
    public function response(StreamableAgentResponse $response): Response
    {
        $stream = parent::response($response);
        assert($stream instanceof StreamedResponse);

        $send = $stream->getCallback();
        assert($send instanceof Closure);

        return $stream->setCallback(function () use ($send): void {
            $ignored = ignore_user_abort(true);

            try {
                if (! (new ReflectionFunction($send))->isGenerator()) {
                    // Without Octane, Laravel already wrapped the generator: each write to a closed connection fails, and the run continues.
                    $send();

                    return;
                }

                foreach ($send() as $chunk) {
                    if ($this->clientIsConnected()) {
                        $this->write($chunk);
                    }
                }
            } finally {
                ignore_user_abort((bool) $ignored);
            }
        });
    }

    /**
     * False after a write found the connection closed.
     */
    protected function clientIsConnected(): bool
    {
        return connection_aborted() === 0;
    }

    protected function write(string $chunk): void
    {
        echo $chunk;

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }

    /**
     * {@inheritdoc}
     */
    protected function headers(): array
    {
        return [...parent::headers(), 'X-Accel-Buffering' => 'no'];
    }

    /**
     * {@inheritdoc}
     */
    protected function parts(StreamableAgentResponse $response): Generator
    {
        try {
            yield from parent::parts($response);
        } finally {
            foreach ($this->endCallbacks as $callback) {
                $callback();
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function yieldPart(array $part): Generator
    {
        if ($part['type'] === 'start' && $this->conversationId !== null) {
            $part['messageMetadata'] = ['conversationId' => $this->conversationId];
        }

        yield from parent::yieldPart($part);
    }

    /**
     * {@inheritdoc}
     */
    protected function finishPart(string $reason, TextUsage $usage): array
    {
        $part = parent::finishPart($reason, $usage);

        $part['messageMetadata'] = [...$part['messageMetadata'], ...$this->answerMetadata];

        return $part;
    }
}
