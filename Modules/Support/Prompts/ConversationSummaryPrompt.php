<?php

namespace Modules\Support\Prompts;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Modules\Support\Models\ConversationSummary;

/**
 * The prompt of ConversationSummaryAgent: the summary before it, and the turns to summarize as a transcript between
 * the tags `<conversation>`.
 *
 * The transcript has the text of each question of the user without the parts that the code wrote (the task line and
 * the request context), each tool call with its arguments, each tool result, and each answer. The tool results are in
 * it, so the summary can copy an exact value from them, and the check can find it there.
 */
final class ConversationSummaryPrompt
{
    public const string Tag = 'conversation';

    /**
     * @param  list<list<Message>>  $turns  the turns to summarize, the oldest first
     * @param  int  $firstTurn  the number of the first of these turns, from 1
     */
    public static function for(?ConversationSummary $previous, array $turns, int $firstTurn): string
    {
        return implode("\n\n", array_filter([
            sprintf('Task: write the summary of the turns %d to %d of the conversation below.', $firstTurn, $firstTurn + count($turns) - 1),
            $previous?->block(),
            UserText::data(self::Tag, self::transcript($turns, $firstTurn)),
        ]));
    }

    /**
     * The turns as text, one block for each turn.
     *
     * @param  list<list<Message>>  $turns
     */
    public static function transcript(array $turns, int $firstTurn): string
    {
        $blocks = [];

        foreach ($turns as $index => $messages) {
            $lines = [sprintf('Turn %d', $firstTurn + $index)];

            foreach ($messages as $message) {
                array_push($lines, ...self::lines($message));
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @return list<string>
     */
    private static function lines(Message $message): array
    {
        if ($message instanceof ToolResultMessage) {
            return array_values($message->toolResults->map(fn (ToolResult $result): string => "Tool result of {$result->name}:\n".$result->text())->all());
        }

        if ($message instanceof AssistantMessage) {
            $lines = $message->toolCalls->map(fn (ToolCall $call): string => sprintf('Tool call: %s %s', $call->name, json_encode($call->arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->values()->all();

            return array_values(filled($message->content) ? ['Assistant: '.trim((string) $message->content), ...$lines] : $lines);
        }

        return ['User: '.self::question((string) $message->content)];
    }

    /**
     * The text of the user in a prompt of QuestionPrompt: the text between the tags `<support_request>`. A message
     * without the tags is the text of the user.
     */
    private static function question(string $prompt): string
    {
        return preg_match('/'.preg_quote(UserText::OpeningTag, '/').'\s*(.*?)\s*'.preg_quote(UserText::ClosingTag, '/').'/s', $prompt, $match) === 1
            ? $match[1]
            : trim($prompt);
    }
}
