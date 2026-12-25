<?php

namespace Modules\Support\Tests\Unit\Streaming;

use Generator;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Laravel\Ai\Streaming\Events\TextStart;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\SourceData;
use Modules\Support\Streaming\SupportChatProtocol;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportChatProtocolTest extends TestCase
{
    use MakesAnswers;

    #[Test]
    public function the_finish_part_has_the_usage_and_the_two_values_of_oktopus(): void
    {
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5400, 180)]);
        $protocol = new SupportChatProtocol;

        $finish = $this->finishPart($protocol, fn () => $protocol->finishWith(false, 54420, 0.47, false));

        $this->assertSame('stop', $finish['finishReason']);
        $this->assertSame(5400, $finish['messageMetadata']['usage']['inputTokens']);
        $this->assertFalse($finish['messageMetadata']['isComplete']);
        $this->assertSame(54420, $finish['messageMetadata']['tokensLeftToday']);
        $this->assertSame(['contextShare' => 0.47, 'isAlmostFull' => false], $finish['messageMetadata']['conversation']);
        $this->assertSame([], $finish['messageMetadata']['sources']);
    }

    #[Test]
    public function the_finish_part_has_the_sources_with_the_slug_the_title_and_the_section(): void
    {
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5400, 180)]);
        $protocol = new SupportChatProtocol;
        $source = SourceData::fromArray(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']);

        $finish = $this->finishPart($protocol, fn () => $protocol->finishWith(true, 100, 0.47, false, [$source]));

        $this->assertSame([['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'section' => ['heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']]], $finish['messageMetadata']['sources']);
        $this->assertFalse($finish['messageMetadata']['noAnswer']);
    }

    #[Test]
    public function the_finish_part_of_a_refusal_has_the_flag(): void
    {
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5400, 180)]);
        $protocol = new SupportChatProtocol;

        $finish = $this->finishPart($protocol, fn () => $protocol->finishWith(true, 100, 0.47, false, noAnswer: true));

        $this->assertTrue($finish['messageMetadata']['noAnswer']);
        $this->assertSame([], $finish['messageMetadata']['sources']);
    }

    #[Test]
    public function above_the_soft_threshold_the_finish_part_says_that_the_conversation_is_almost_full(): void
    {
        SupportAgent::fake([$this->textResponse(self::AnswerText, 10200, 180)]);
        $protocol = new SupportChatProtocol;

        $finish = $this->finishPart($protocol, fn () => $protocol->finishWith(true, 100, 0.87, true));

        $this->assertSame(['contextShare' => 0.87, 'isAlmostFull' => true], $finish['messageMetadata']['conversation']);
    }

    #[Test]
    public function without_the_values_the_finish_part_is_the_part_of_the_sdk(): void
    {
        SupportAgent::fake([$this->textResponse(self::AnswerText, 5400, 180)]);

        $finish = $this->finishPart(new SupportChatProtocol, fn () => null);

        $this->assertSame(['usage'], array_keys($finish['messageMetadata']));
    }

    #[Test]
    public function the_response_tells_a_proxy_not_to_hold_the_parts(): void
    {
        SupportAgent::fake([$this->textResponse()]);

        $response = (new SupportAgent)->stream('Why is my fare higher?')->usingProtocol(new SupportChatProtocol)->toResponse(request());

        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $this->assertSame('v1', $response->headers->get('x-vercel-ai-ui-message-stream'));
    }

    #[Test]
    public function a_stream_that_fails_has_an_error_part_and_no_finish_part(): void
    {
        SupportAgent::fake(fn () => throw ProviderConnectionException::forProvider('anthropic'));
        $protocol = new SupportChatProtocol;
        $protocol->finishWith(true, 100, 0.47, false);

        $content = TestResponse::fromBaseResponse(
            (new SupportAgent)->stream('Why is my fare higher?')->usingProtocol($protocol)->toResponse(request()),
        )->streamedContent();

        $this->assertStringContainsString('"type":"error"', $content);
        $this->assertStringNotContainsString('"type":"finish"', $content);
        $this->assertStringNotContainsString('tokensLeftToday', $content);
    }

    /**
     * The fake divides a text at its spaces, so the marker arrives in two deltas.
     */
    #[Test]
    public function the_text_has_no_marker_and_each_source_is_a_part_before_the_finish_part(): void
    {
        SupportAgent::fake([$this->textResponse("Open the trip.\n\nTap Pay.\n\n[SOURCE: pay-an-unpaid-trip]\n[SOURCE: payment-methods]")]);
        $protocol = new SupportChatProtocol;
        $sources = [
            SourceData::fromArray(['slug' => 'pay-an-unpaid-trip', 'title' => 'Settle an unpaid trip', 'heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']),
            SourceData::fromArray(['slug' => 'payment-methods', 'title' => 'Add a card']),
        ];

        $parts = $this->streamedParts($protocol, fn () => $protocol->finishWith(true, 100, 0.47, false, $sources));

        $this->assertSame("Open the trip.\n\nTap Pay.", implode('', array_column($parts, 'delta')));
        $this->assertNotContains('', array_column($parts, 'delta'));
        $this->assertSame(['text-end', 'finish-step', 'source-document', 'source-document', 'finish'], array_column(array_slice($parts, -5), 'type'));
        $this->assertSame([
            ['type' => 'source-document', 'sourceId' => 'pay-an-unpaid-trip', 'mediaType' => 'text/markdown', 'title' => 'Settle an unpaid trip', 'providerMetadata' => ['oktopus' => ['section' => ['heading' => 'Pay in the app', 'anchor' => 'pay-in-the-app']]]],
            ['type' => 'source-document', 'sourceId' => 'payment-methods', 'mediaType' => 'text/markdown', 'title' => 'Add a card'],
        ], array_slice($parts, -3, 2));
    }

    #[Test]
    public function a_refusal_has_no_marker_in_its_text_and_no_source_part(): void
    {
        SupportAgent::fake([$this->textResponse("I do not have information about tips.\n\n[NO_ANSWER]")]);
        $protocol = new SupportChatProtocol;

        $parts = $this->streamedParts($protocol, fn () => $protocol->finishWith(true, 100, 0.47, false, noAnswer: true));

        $this->assertSame('I do not have information about tips.', implode('', array_column($parts, 'delta')));
        $this->assertNotContains('source-document', array_column($parts, 'type'));
    }

    /**
     * The transcript has no text part for a text that had only a marker, so the stream has none.
     */
    #[Test]
    public function a_text_that_has_only_a_marker_gives_no_text_part(): void
    {
        SupportAgent::fake([$this->textResponse('[SOURCE: payment-methods]')]);

        $types = array_column($this->streamedParts(new SupportChatProtocol, fn () => null), 'type');

        $this->assertSame(['start', 'start-step', 'finish-step', 'finish'], $types);
    }

    /**
     * Each text has its own filter: the text that the first one holds does not go into the second one.
     */
    #[Test]
    public function two_texts_of_one_run_have_two_filters(): void
    {
        $run = new StreamableAgentResponse('run-1', function (): Generator {
            yield new StreamStart('1', 'anthropic', 'claude-sonnet-5-5', 0);
            yield new TextStart('2', 'text-1', 0);
            yield new TextDelta('3', 'text-1', "I look at the trip.\n[SOURCE:", 0);
            yield new TextEnd('4', 'text-1', 0);
            yield new StreamStart('5', 'anthropic', 'claude-sonnet-5-5', 0);
            yield new TextStart('6', 'text-2', 0);
            yield new TextDelta('7', 'text-2', ' paid] is its state.', 0);
            yield new TextEnd('8', 'text-2', 0);
            yield new StreamEnd('9', 'stop', new TextUsage, 0);
        }, new Meta('anthropic', 'claude-sonnet-5-5'));

        $deltas = array_values(array_filter($this->partsOf($run->usingProtocol(new SupportChatProtocol)), fn (array $part): bool => $part['type'] === 'text-delta'));

        $this->assertSame([['text-1', 'I look at the trip.'], ['text-2', ' paid] is its state.']], array_map(fn (array $part): array => [$part['id'], $part['delta']], $deltas));
    }

    /**
     * Streams one answer of the fake through the protocol, and returns the `finish` part. The callback runs in
     * then(), where StreamQuestion gives the protocol its values.
     *
     * @return array<string, mixed>
     */
    private function finishPart(SupportChatProtocol $protocol, callable $then): array
    {
        $finish = array_slice($this->streamedParts($protocol, $then), -1)[0];

        $this->assertSame('finish', $finish['type']);

        return $finish;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function streamedParts(SupportChatProtocol $protocol, callable $then): array
    {
        return $this->partsOf((new SupportAgent)->stream('Why is my fare higher?')->usingProtocol($protocol)->then($then));
    }

    /**
     * Each part of the response, without the last frame `[DONE]`.
     *
     * @return list<array<string, mixed>>
     */
    private function partsOf(StreamableAgentResponse $stream): array
    {
        $frames = explode("\n\n", trim(TestResponse::fromBaseResponse($stream->toResponse(request()))->streamedContent()));

        return array_map(fn (string $frame): array => (array) json_decode(substr($frame, strlen('data: ')), true), array_slice($frames, 0, -1));
    }
}
