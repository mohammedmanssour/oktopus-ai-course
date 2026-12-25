<?php

namespace Modules\Support\Prompts;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Modules\Support\HelpArticles\AnswerSources;
use Modules\Support\Http\Requests\StoreQuestionRequest;

/**
 * The prompt of SearchQuestionAgent (ADR 0045): the last turns between the tags `<conversation>`, and the newest message
 * between the tags of the text of a user.
 *
 * A turn has two texts only: the question of the user, and the answer without its markers. It has no tool result, no
 * help article, and no request context. The subject of a follow-up question is in the two texts, and less text is less
 * cost and less personal data. UserText removes each tag of a delimiter from the texts.
 */
final class SearchQuestionPrompt
{
    /** The most characters of one answer. The subject of an answer is at its start. */
    public const int MaxAnswerLength = 800;

    /**
     * @param  list<list<Message>>  $turns  the turns before the message, the oldest first
     */
    public static function for(string $question, array $turns): string
    {
        $lines = [];

        foreach ($turns as $messages) {
            $lines[] = 'User: '.self::questionOf($messages);
            $answer = self::answerOf($messages);

            if ($answer !== '') {
                $lines[] = 'Assistant: '.mb_substr($answer, 0, self::MaxAnswerLength);
            }
        }

        return implode("\n\n", array_filter([
            'Task: write the search question for the newest message.',
            $lines === [] ? null : UserText::data(ConversationSummaryPrompt::Tag, implode("\n", $lines)),
            UserText::block($question, StoreQuestionRequest::MAX_LENGTH),
        ]));
    }

    /**
     * The question of the user in a turn, without the parts that code wrote.
     *
     * @param  list<Message>  $messages
     */
    public static function questionOf(array $messages): string
    {
        return $messages === [] ? '' : QuestionPrompt::questionOf((string) $messages[0]->content);
    }

    /**
     * The text of the last assistant message of a turn, without its markers.
     *
     * @param  list<Message>  $messages
     */
    private static function answerOf(array $messages): string
    {
        $answers = array_filter($messages, fn (Message $message): bool => $message instanceof AssistantMessage && filled($message->content));

        return $answers === [] ? '' : trim(AnswerSources::withoutMarkers((string) end($answers)->content));
    }
}
