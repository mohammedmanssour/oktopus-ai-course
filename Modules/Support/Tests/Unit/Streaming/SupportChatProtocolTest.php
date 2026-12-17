<?php

namespace Modules\Support\Tests\Unit\Streaming;

use Illuminate\Testing\TestResponse;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Modules\Support\Agents\SupportAgent;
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

        $finish = $this->finishPart($protocol, fn () => $protocol->finishWith(false, 54420));

        $this->assertSame('stop', $finish['finishReason']);
        $this->assertSame(5400, $finish['messageMetadata']['usage']['inputTokens']);
        $this->assertFalse($finish['messageMetadata']['isComplete']);
        $this->assertSame(54420, $finish['messageMetadata']['tokensLeftToday']);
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
        $protocol->finishWith(true, 100);

        $content = TestResponse::fromBaseResponse(
            (new SupportAgent)->stream('Why is my fare higher?')->usingProtocol($protocol)->toResponse(request()),
        )->streamedContent();

        $this->assertStringContainsString('"type":"error"', $content);
        $this->assertStringNotContainsString('"type":"finish"', $content);
        $this->assertStringNotContainsString('tokensLeftToday', $content);
    }

    /**
     * Streams one answer of the fake through the protocol, and returns the `finish` part. The callback runs in
     * then(), where StreamQuestion gives the protocol its values.
     *
     * @return array<string, mixed>
     */
    private function finishPart(SupportChatProtocol $protocol, callable $then): array
    {
        $response = (new SupportAgent)->stream('Why is my fare higher?')->usingProtocol($protocol)->then($then)->toResponse(request());

        $frames = explode("\n\n", trim(TestResponse::fromBaseResponse($response)->streamedContent()));
        $finish = json_decode(substr($frames[count($frames) - 2], strlen('data: ')), true);

        $this->assertIsArray($finish);
        $this->assertSame('finish', $finish['type']);

        return $finish;
    }
}
