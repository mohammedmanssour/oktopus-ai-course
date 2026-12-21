<?php

namespace Modules\Support\Streaming;

use Closure;
use Generator;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Protocols\VercelDataProtocol;

/**
 * The stream protocol of the chat route: the UI message stream of the Vercel AI SDK, with two things of Oktopus.
 *
 * The `finish` part has `messageMetadata`, and the protocol of the SDK puts the token usage there. Oktopus adds
 * `isComplete` and `tokensLeftToday`, the two values that the JSON route gives next to the text: the page shows an
 * answer at a limit as partial, and the user sees what is left of the daily token budget. It also adds
 * `conversation`: the share of the context limit that the context uses after the run (`contextShare`), and
 * `isAlmostFull`, true above the soft threshold (ContextLimit, ADR 0022). The page warns the user before the
 * conversation is full. StreamQuestion gives the values when the run ends, before the protocol writes the `finish`
 * part. A stream that fails has no `finish` part.
 *
 * The `start` part has `messageMetadata` with `conversationId`: the id of the stored conversation, which the server
 * made (ADR 0026). The client sends it with the next message. The `id` that `useChat` sends is not read.
 *
 * whenTheStreamEnds() runs a callback when the parts end, for each reason: the last part, an error, or a client that
 * closed the connection (PHP runs the `finally` of a generator when it is destroyed). StreamQuestion releases the
 * lock of the conversation there.
 *
 * Without `X-Accel-Buffering: no`, a proxy such as nginx can hold each part, and the client gets the whole stream
 * at the end of the run. The protocol of the SDK does not send the header.
 */
class SupportChatProtocol extends VercelDataProtocol
{
    /** @var array{isComplete: bool, tokensLeftToday: int, conversation: array{contextShare: float, isAlmostFull: bool}}|array{} */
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
     */
    public function finishWith(bool $isComplete, int $tokensLeftToday, float $contextShare, bool $isAlmostFull): void
    {
        $this->answerMetadata = [
            'isComplete' => $isComplete,
            'tokensLeftToday' => $tokensLeftToday,
            'conversation' => ['contextShare' => $contextShare, 'isAlmostFull' => $isAlmostFull],
        ];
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
