<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Modules\Support\Conversations\Conversation;
use Modules\Support\Tests\Support\MakesAnswers;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use MakesAnswers;

    #[Test]
    public function a_new_conversation_has_no_history_and_the_first_turn_runs_next(): void
    {
        $conversation = new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77');

        $this->assertSame([], $conversation->history);
        $this->assertSame([1, 1, 0], [$conversation->turn, $conversation->firstTurn, $conversation->lastTurn()]);
    }

    #[Test]
    public function a_history_after_a_summary_starts_at_its_first_turn(): void
    {
        $conversation = new Conversation('019b2f61-0c4e-7a3b-9e11-5d2a7c8b4f77', $this->oneTurn('And the estimate?', '44.98 AED.'), 8, 7);

        $this->assertSame([7, 8, 7], [$conversation->firstTurn, $conversation->turn, $conversation->lastTurn()]);
    }
}
