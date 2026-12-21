<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Support\Actions\StartConversation;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StartConversationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_writes_the_row_of_the_user_in_the_app_and_returns_a_conversation_with_no_history(): void
    {
        $user = User::factory()->create();

        $conversation = StartConversation::make()->handle($user, Channel::DriverApp, 'How much did I earn last week?');

        $this->assertTrue(Str::isUuid($conversation->id));
        $this->assertSame([[], 1, 1], [$conversation->history, $conversation->turn, $conversation->firstTurn]);
        $stored = StoredConversation::query()->findOrFail($conversation->id);
        $this->assertTrue($stored->user->is($user));
        $this->assertSame([$user->getMorphClass(), Channel::DriverApp, 'How much did I earn last week?'], [$stored->participant_type, $stored->channel, $stored->title]);
    }

    #[Test]
    public function the_title_is_the_first_whole_words_of_the_question_and_no_model_writes_it(): void
    {
        $question = 'Why was the final fare of my trip on Tuesday evening higher than the estimate that the app showed me?';

        $conversation = StartConversation::make()->handle(User::factory()->create(), Channel::UserApp, $question);

        $this->assertSame('Why was the final fare of my trip on Tuesday evening...', StoredConversation::query()->findOrFail($conversation->id)->title);
    }
}
