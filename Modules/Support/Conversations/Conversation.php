<?php

namespace Modules\Support\Conversations;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Step;

/**
 * One conversation of a user with SupportAgent, as the caller of the agent holds it: its id, the history, and the
 * number of the turn that runs next.
 *
 * The history is the messages of the earlier turns, as the AI provider gets them again: the prompt of each turn,
 * each assistant message with its tool calls, and each tool result. The AI provider keeps no state between two
 * turns, so each step of a turn sends the whole history.
 *
 * The object comes from the code, never from a client: a client can change each earlier message that it sends.
 * RunConversationScript holds it in memory for a script. Module 9 reads it from the stored conversation.
 */
final readonly class Conversation
{
    /**
     * @param  string  $id  a UUID that the caller makes: the rows of the context inspector have it
     * @param  list<Message>  $history  the messages of the earlier turns, the oldest first
     * @param  int  $turn  the number of the turn that runs next, from 1
     */
    public function __construct(
        public string $id,
        public array $history = [],
        public int $turn = 1,
    ) {}

    /**
     * A new conversation: no history, and the first turn runs next.
     */
    public static function start(): self
    {
        return new self((string) Str::uuid7());
    }

    /**
     * The conversation after one turn: the history has the prompt of the turn and each message of its run. A step
     * of the run gives one assistant message, with its text and its tool calls, and one message with the tool
     * results when it has them. The messages come from the steps of the response, so a direct run and a stream give
     * the same history.
     */
    public function after(string $prompt, AgentResponse $response): self
    {
        $messages = [new UserMessage($prompt)];

        foreach ($response->steps as $step) {
            /** @var Step $step */
            $messages[] = new AssistantMessage($step->text, new Collection($step->toolCalls), $step->replayBlocks, $step->meta->provider);

            if ($step->toolResults !== []) {
                $messages[] = new ToolResultMessage(new Collection($step->toolResults));
            }
        }

        return new self($this->id, [...$this->history, ...$messages], $this->turn + 1);
    }
}
