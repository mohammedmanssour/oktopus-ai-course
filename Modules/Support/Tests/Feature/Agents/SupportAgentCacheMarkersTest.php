<?php

namespace Modules\Support\Tests\Feature\Agents;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiManager;
use Modules\Support\Agents\SupportAgent;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The request body that the Anthropic gateway sends for SupportAgent: the three cache markers of ADR 0025, at the
 * places where the AI provider reads them. A fake of the SDK does not build the body, so this test fakes HTTP.
 */
class SupportAgentCacheMarkersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.default' => 'anthropic', 'ai.providers.anthropic.key' => 'test-key', 'inspector.enabled' => false]);

        // The base TestCase fakes SupportAgent, and the SDK has no method to remove a fake. This test needs the real
        // gateway, so it removes the fake of SupportAgent only. Http::fake() below answers each request.
        (fn () => $this->fakeAgentGateways = array_diff_key($this->fakeAgentGateways, [SupportAgent::class => true]))->call(app(AiManager::class));

        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_01',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => 'Your last trip cost 42.50 AED.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 4, 'cache_read_input_tokens' => 4954, 'cache_creation_input_tokens' => 0, 'output_tokens' => 12],
        ])]);
    }

    #[Test]
    public function the_last_tool_the_instructions_and_the_messages_each_have_a_marker_with_the_default_lifetime(): void
    {
        config(['support.cache.history' => true]);

        $response = (new SupportAgent(User::factory()->create()))->prompt('How much did I pay for my last trip?', model: 'claude-sonnet-5-5');

        $body = $this->body();
        $tools = $body['tools'];

        $this->assertSame(['type' => 'ephemeral'], $tools[array_key_last($tools)]['cache_control']);
        $this->assertCount(1, array_filter($tools, fn (array $tool): bool => isset($tool['cache_control'])));
        $this->assertSame(['type' => 'ephemeral'], $body['system'][array_key_last($body['system'])]['cache_control']);
        $this->assertSame(['type' => 'ephemeral'], $body['cache_control']);

        $this->assertSame(4958, $response->usage->inputTokens);
        $this->assertSame(4954, $response->usage->cacheReadInputTokens);
    }

    #[Test]
    public function without_the_marker_of_the_history_the_two_stable_parts_keep_their_markers(): void
    {
        config(['support.cache.history' => false]);

        (new SupportAgent(User::factory()->create()))->prompt('How much did I pay for my last trip?', model: 'claude-sonnet-5-5');

        $body = $this->body();

        $this->assertArrayNotHasKey('cache_control', $body);
        $this->assertArrayHasKey('cache_control', $body['tools'][array_key_last($body['tools'])]);
        $this->assertArrayHasKey('cache_control', $body['system'][array_key_last($body['system'])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        $requests = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'api.anthropic.com'));

        $this->assertCount(1, $requests);

        return $requests[0][0]->data();
    }
}
