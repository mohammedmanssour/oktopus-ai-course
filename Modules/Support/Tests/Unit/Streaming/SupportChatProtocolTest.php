<?php

namespace Modules\Support\Tests\Unit\Streaming;

use Illuminate\Testing\TestResponse;
use Laravel\Ai\Exceptions\ProviderConnectionException;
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
