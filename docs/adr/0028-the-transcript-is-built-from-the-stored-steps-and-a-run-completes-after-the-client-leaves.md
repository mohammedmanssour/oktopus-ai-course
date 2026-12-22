# The transcript is built from the stored steps, and a run completes after the client leaves

ADR 0026 stored each conversation on the server, and ADR 0027 gave it an owner and an app. The chat page still held the messages in memory. After a reload, the page was empty: no route returned a stored conversation.

A short route that returned `role` and `content` of each row showed three losses. The first message of Omar had 378 characters, and 352 of them came from the code: the task line, `<request_context>`, and the tags. Each row had `"tool_calls": []`, because the route did not read the column `steps`: the live stream had shown four tool calls in two turns. Each answer was one text, with no status.

A fourth loss was not in the rows. Omar asked "Which of my trips in November had a final fare above the estimate?" and the client closed the connection after the first tool result. Octane with FrankenPHP stops the generator of a stream at the first write to a closed connection. The run stopped after its first step. That step was in the daily token budget, but the SDK stores a turn after the last event, so the conversation kept no question and no answer. To the next question, "What did you find?", the assistant described the trips of the two earlier turns.

The conversation has two readers. The model reads the history. The user reads the transcript.

- **The transcript is built from the stored rows.** `Transcript::messages()` gives a UI message of `useChat` for each row. A user row gives the text between the tags `<support_request>` of the stored prompt (`QuestionPrompt::questionOf()`). An assistant row gives the parts of each step in the sequence of the stream: `step-start`, the reasoning, the text, and each tool call with its input and its output. `Vercel::toUiMessages()` of the SDK puts the text of a turn before its tool calls and has no step parts, so Oktopus does not use it. A tool call with no result, in a failed turn, has the state `output-error`. A call that waits for an approval has the state `approval-requested`.
- **The prompt is stored as it was sent.** The user row is the record of what the model read. Code wrote the tags, and `UserText` removes each tag from the text of a user, so the read of the question is exact.
- **Three routes in each app.** `GET support/conversations` (the list, with a cursor), `GET support/conversations/{conversation}` (a page of 10 turns, `is_running`, and the state of the context before the next turn), and `DELETE support/conversations/{conversation}`. The route binding of `{conversation}` calls `LoadConversation::find()` with the user and the app of the credential (ADR 0027). The routes make no request to the AI provider, and they have their own limit: 120 reads an hour for each user.
- **A run completes after the client leaves.** `SupportChatProtocol::response()` gives Octane a callback that is not a generator. It reads each part to the end, and writes a part only while the client is connected. `ignore_user_abort(true)` keeps PHP from ending the request at a write to a closed connection. The SDK then stores the turn, the lock is released, the log has the line of the answer, and each step counts in the budget.
- **A client that comes back during a run** reads `is_running: true` and polls the transcript. A new message in that time gets the 409 `conversation_busy` (ADR 0026).

With the fix, the same question with the same closed connection completed: 2 steps, 14,807 input and 468 output tokens, and a stored turn with the status `completed`. Right after the close, the transcript said `is_running: true` with 6 messages. After the run, it had 8. To "What did you find?", the assistant gave the 6 trips of November from that turn. The loaded transcript of three turns had 14 parts, and each one was the same as the part that `useChat` built from the live stream. The live page had one more part: an empty reasoning part, with no text to store.

## Considered Options

- **The column `content` only.** Rejected: it gives the prompt in place of the question, no tool call, and no status.
- **`Vercel::toUiMessages()` of the SDK.** Rejected: a loaded turn shows the answer before the tool calls that it came from, and has no step parts.
- **A copy of the UI messages in a new table.** Rejected: two copies of one conversation become different, and each change of the stream needs a migration.
- **The question in its own column.** Rejected: the SDK writes the row, so Oktopus must change the row after each write, and the prompt is still the record of what the model read.
- **The messages that the client holds (`localStorage`).** Rejected: the transcript is then on one device, and the client can change it.
- **A run that stops with the client, a user row stored first, and the status "interrupted".** Rejected: the user pays for the steps and gets no answer, and the next turn has a question with no answer in its history.
- **A resumable stream.** Rejected for now: it needs a store of the parts and a second route that sends them again. The transcript and the poll give the same result to a client that comes back.

## Consequences

- A loaded conversation has the parts of the live stream. `ConversationsControllerTest` compares the two for a faked run.
- The prompt of a question must keep the tags `<support_request>`. `QuestionPromptTest` reads a stored prompt of 2026-12-22. A new prompt form must keep the old rows readable.
- A closed page costs the rest of its run. The step limit (5 steps), the context limit, and the daily token budget give the maximum: approximately $0.25 for one turn with `claude-sonnet-5-5` (60,000 input tokens and 10,000 output tokens). The Octane worker stays busy to the end of the run, as for a client that reads to the end.
- A retry during a run gets a 409. The client reads the transcript and waits for `is_running: false`.
- A failed turn shows its steps and the status `failed`. The next turn sends a tool call with no result with the text of the SDK: the call "may or may not have run". For a read tool that is harmless. Module 20 makes it safe for a tool that writes.
- A turn that waits for an approval keeps its calls with the state `approval-requested`. No tool of Oktopus asks for an approval before Module 19. `TranscriptTest` holds the form.
- ADR 0016 has a note: a client that closes a stream no longer stops the run of a stored conversation.
- The transcript is not an export for an admin. Module 27 gives an admin the trace of a run.
