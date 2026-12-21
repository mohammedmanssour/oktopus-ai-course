<?php

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Support\Data\QuestionData;

/**
 * The body that `useChat` of the Vercel AI SDK sends to the chat route: `id`, `trigger`, and `messages`, the whole
 * chat as the browser has it. The page adds `trip_id` when the user asks about one trip, and `conversation_id`
 * when the question continues a stored conversation.
 *
 * The request reads one thing from `messages`: the text of the last message, and only when that message is a
 * message of the user. That text is the question. Each other message comes from the browser, and the user can
 * change it: an assistant message or a tool result from the client is text of the user, whatever its role says.
 * So no earlier message reaches the model: the server reads the history of the conversation from its store (ADR
 * 0026). The `id` of `useChat` is a name that the browser made, and the request does not read it.
 */
class StoreChatMessageRequest extends FormRequest
{
    /**
     * The question is not a field of the body: it is the text of the last message of the user. A `question` that a
     * client sends is replaced, so the old body of the route does not pass.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['question' => $this->textOfTheLastUserMessage()]);
    }

    /**
     * The question has the size limit of the questions route. The request checks only that the trip is a number:
     * PrepareQuestion checks that it is a trip of the user.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'messages' => ['required', 'array'],
            'question' => ['required', 'string', 'max:'.StoreQuestionRequest::MAX_LENGTH],
            'trip_id' => ['nullable', 'integer'],
            'conversation_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => 'The last message must be a message of the user, with text.',
            'question.max' => 'The last message must not be greater than :max characters.',
        ];
    }

    public function toDTO(): QuestionData
    {
        return QuestionData::fromRequest($this);
    }

    /**
     * The text parts of the last message, joined. Null when the body has no messages, when the last message is
     * not a message of the user, or when it has no text: the validation then refuses the request.
     */
    private function textOfTheLastUserMessage(): ?string
    {
        $messages = $this->input('messages');
        $last = is_array($messages) ? end($messages) : null;

        if (! is_array($last) || ($last['role'] ?? null) !== 'user' || ! is_array($last['parts'] ?? null)) {
            return null;
        }

        $text = '';

        foreach ($last['parts'] as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return $text === '' ? null : $text;
    }
}
