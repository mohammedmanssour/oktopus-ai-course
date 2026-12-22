<?php

namespace Modules\Support\Tests\Feature\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Support\Tests\Support\StoresTurns;
use Modules\Trips\Models\Trip;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ConversationsControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        MakesAnswers,
        RefreshDatabase,
        StoresTurns;

    /** The routes with `{conversation}`, by name. A new route with the parameter must be added here, and it gets the four cases. */
    private const array ConversationRoutes = [
        'driver.support.conversations.destroy',
        'driver.support.conversations.show',
        'support.conversations.destroy',
        'support.conversations.show',
    ];

    #[Test]
    public function the_list_has_the_conversations_of_the_user_in_the_app_with_a_turn_the_newest_turn_first(): void
    {
        $omar = User::factory()->create();
        $older = StoredConversation::factory()->ownedBy($omar)->create();
        $newer = StoredConversation::factory()->ownedBy($omar)->create();
        StoredConversation::factory()->ownedBy($omar)->create();
        StoredConversation::factory()->ownedBy($omar)->inDriverApp()->create();
        $other = StoredConversation::factory()->create();
        $this->storeTurns($newer, 1);
        $this->travel(1)->minutes();
        $this->storeTurns($older, 1);
        $this->storeTurns($other, 1);

        $response = $this->as($omar)->getJson(route('support.conversations.index'))->assertOk();

        $this->assertSame([$older->id, $newer->id], $response->json('data.*.id'));
        $this->assertSame(['id', 'title', 'last_turn_at', 'created_at'], array_keys($response->json('data.0')));
        $this->assertNull($response->json('meta.next_cursor'));
    }

    #[Test]
    public function the_transcript_has_the_question_of_the_user_and_the_parts_that_the_stream_sent(): void
    {
        $omar = User::factory()->create();
        $trip = Trip::factory()->for($omar, 'rider')->paid()->create();
        SupportAgent::fake([new ToolCall('call-1', 'LookupTrip', ['trip_id' => $trip->id]), $this->textResponse()]);

        $stream = $this->as($omar)->postJson(route('support.chat'), [
            'id' => 'twR6xQx0DvNdP418',
            'trigger' => 'submit-message',
            'trip_id' => $trip->id,
            'messages' => [['id' => 'm1', 'role' => 'user', 'parts' => [['type' => 'text', 'text' => 'Why is my final fare higher?']]]],
        ])->assertOk();
        $streamed = $this->streamParts($stream);
        $conversationId = $streamed[0]['messageMetadata']['conversationId'];

        $messages = $this->as($omar)->getJson(route('support.conversations.show', $conversationId))->assertOk()->json('data.messages');

        $this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
        $this->assertSame([['type' => 'text', 'text' => 'Why is my final fare higher?']], $messages[0]['parts']);
        $this->assertSame($this->uiParts($streamed), $messages[1]['parts']);
        $this->assertSame('output-available', $messages[1]['parts'][1]['state']);
        $this->assertStringStartsWith("Trip {$trip->id}. Status: ", $messages[1]['parts'][1]['output']);
        $this->assertSame('completed', $messages[1]['metadata']['status']);
    }

    #[Test]
    public function the_transcript_gives_the_newest_10_turns_and_a_cursor_for_the_older_turns(): void
    {
        $omar = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($omar)->create();
        $this->storeTurns($stored, 12);

        $first = $this->as($omar)->getJson(route('support.conversations.show', $stored->id))->assertOk();
        $second = $this->as($omar)->getJson(route('support.conversations.show', $stored->id).'?cursor='.$first->json('meta.next_cursor'))->assertOk();

        $this->assertSame($this->questions(3, 12), $this->questionsOf($first));
        $this->assertSame($this->questions(1, 2), $this->questionsOf($second));
        $this->assertNull($second->json('meta.next_cursor'));
    }

    #[Test]
    public function the_transcript_says_that_a_run_is_in_progress_while_a_run_holds_the_lock(): void
    {
        $omar = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($omar)->create();
        $this->storeTurns($stored, 1);

        $lock = ConversationLock::take($stored->id);
        $this->as($omar)->getJson(route('support.conversations.show', $stored->id))->assertJsonPath('data.is_running', true);
        $lock->release();
        $this->as($omar)->getJson(route('support.conversations.show', $stored->id))->assertJsonPath('data.is_running', false);
    }

    #[Test]
    public function the_transcript_gives_the_state_of_the_context_before_the_next_turn(): void
    {
        $omar = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($omar)->create();
        $this->storeTurns($stored, 1);

        $context = $this->as($omar)->getJson(route('support.conversations.show', $stored->id))->json('data.context');
        $this->assertFalse($context['is_full']);
        $this->assertGreaterThan(0, $context['share']);

        config(['support.conversations.context_limit' => 100]);
        $this->as($omar)->getJson(route('support.conversations.show', $stored->id))
            ->assertJsonPath('data.context.is_almost_full', true)
            ->assertJsonPath('data.context.is_full', true);
    }

    #[Test]
    public function the_owner_deletes_a_conversation_with_its_messages_and_summaries(): void
    {
        $omar = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($omar)->create();
        $this->storeTurns($stored, 2);
        ConversationSummary::factory()->create(['conversation_id' => $stored->id]);

        $this->as($omar)->deleteJson(route('support.conversations.destroy', $stored->id))->assertNoContent();

        $this->assertModelMissing($stored);
        $this->assertSame(0, $stored->messages()->count());
        $this->assertSame(0, ConversationSummary::query()->where('conversation_id', $stored->id)->count());
    }

    #[Test]
    public function a_conversation_with_a_run_in_progress_is_not_deleted_and_gives_409_busy(): void
    {
        $omar = User::factory()->create();
        $stored = StoredConversation::factory()->ownedBy($omar)->create();
        $lock = ConversationLock::take($stored->id);

        $this->as($omar)->deleteJson(route('support.conversations.destroy', $stored->id))
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'conversation_busy');

        $lock->release();
        $this->assertModelExists($stored);
    }

    #[Test]
    public function each_route_with_a_conversation_gives_the_same_404_for_the_four_cases_and_changes_nothing(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route): bool => in_array('conversation', $route->parameterNames(), true))
            ->mapWithKeys(fn (RouteDefinition $route): array => [(string) $route->getName() => $route])
            ->sortKeys();
        $this->assertSame(self::ConversationRoutes, $routes->keys()->all());

        foreach ($routes as $name => $route) {
            $channel = str_starts_with($name, 'driver.') ? Channel::DriverApp : Channel::UserApp;
            $owner = $this->userWithRole(Role::Driver);
            $method = $route->methods()[0];
            $mine = StoredConversation::factory()->ownedBy($owner)->create(['channel' => $channel]);
            $otherUser = StoredConversation::factory()->ownedBy($this->userWithRole(Role::Driver))->create(['channel' => $channel]);
            $otherApp = StoredConversation::factory()->ownedBy($owner)->create(['channel' => $channel === Channel::UserApp ? Channel::DriverApp : Channel::UserApp]);
            $deleted = tap(StoredConversation::factory()->ownedBy($owner)->create(['channel' => $channel]))->delete();

            foreach ([$otherUser->id, $otherApp->id, $deleted->id, '019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77'] as $id) {
                $this->app['auth']->forgetGuards();
                $this->withToken($this->tokenFor($owner, $channel))->json($method, route($name, $id))
                    ->assertNotFound()
                    ->assertJsonPath('message', 'No query results for model ['.StoredConversation::class."] {$id}");
            }

            $this->app['auth']->forgetGuards();
            $this->withToken($this->tokenFor($owner, $channel))->json($method, route($name, $mine->id))->assertSuccessful();
            $this->assertModelExists($otherUser);
            $this->assertModelExists($otherApp);
            $this->assertContains('throttle:support-conversations', $route->gatherMiddleware(), "{$name} has the limit of the reads");
        }
    }

    #[Test]
    public function an_id_that_is_not_a_uuid_matches_no_route(): void
    {
        $this->as(User::factory()->create())->getJson('/api/support/conversations/1%20OR%201=1')->assertNotFound();
    }

    private function as(User $user, Channel $channel = Channel::UserApp): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenFor($user, $channel));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function streamParts(TestResponse $response): array
    {
        $frames = explode("\n\n", trim($response->streamedContent()));

        return array_values(array_filter(array_map(fn (string $frame): mixed => json_decode(substr($frame, strlen('data: ')), true), $frames), is_array(...)));
    }

    /**
     * The parts of the message that `useChat` builds from the parts of the stream: a step, a text, and a tool call
     * with its result.
     *
     * @param  list<array<string, mixed>>  $streamed
     * @return list<array<string, mixed>>
     */
    private function uiParts(array $streamed): array
    {
        /** @var list<array<string, mixed>> $parts */
        $parts = [];
        $tools = [];

        foreach ($streamed as $part) {
            if ($part['type'] === 'start-step') {
                $parts[] = ['type' => 'step-start'];
            } elseif ($part['type'] === 'text-start') {
                $parts[] = ['type' => 'text', 'text' => '', 'state' => 'done'];
            } elseif ($part['type'] === 'text-delta') {
                $last = count($parts) - 1;
                $parts[$last]['text'] = (string) $parts[$last]['text'].$part['delta'];
            } elseif ($part['type'] === 'tool-input-available') {
                $tools[$part['toolCallId']] = count($parts);
                $parts[] = ['type' => 'tool-'.$part['toolName'], 'toolCallId' => $part['toolCallId'], 'state' => 'input-available', 'input' => $part['input']];
            } elseif ($part['type'] === 'tool-output-available') {
                $index = $tools[$part['toolCallId']];
                $parts[$index]['state'] = 'output-available';
                $parts[$index]['output'] = $part['output'];
            }
        }

        return array_values($parts);
    }

    /**
     * @return list<string>
     */
    private function questions(int $from, int $to): array
    {
        return array_map(fn (int $turn): string => "Question {$turn}?", range($from, $to));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<string>
     */
    private function questionsOf(TestResponse $response): array
    {
        /** @var list<array{role: string, parts: list<array{text?: string}>}> $messages */
        $messages = $response->json('data.messages');

        return array_values(array_map(fn (array $message): string => (string) ($message['parts'][0]['text'] ?? ''), array_filter($messages, fn (array $message): bool => $message['role'] === 'user')));
    }
}
