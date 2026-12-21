# A conversation is stored on the server: the SDK writes each turn, and Oktopus reads the history from the first turn without a summary

Module 8 built each part of a long conversation: the context limit, compaction, the summary, the notes, and the prompt cache. But only a conversation script had a history: `RunConversationScript` held it in memory. The chat route read one message and gave the agent no conversation. When each turn of the script `layla-follow-up` ran through the action of the chat route, the checks of turns 2, 3, and 4 failed (eval run 57): to "And the one before it?", the assistant answered that it could not see the earlier part of the conversation, and each turn started at approximately 4,950 input tokens, the size of one question. The eval `conversation` passed, and it measured a path that no rider uses.

A conversation is stored on the server.

- **The SDK writes each turn.** `SupportAgent` uses the trait `RemembersConversations`. After a run, the middleware of the SDK writes one user row with the prompt and one assistant row with each step, tool call, and tool result, to the tables `agent_conversations` and `agent_conversation_messages`. A run that fails after its first step is stored with the status `failed`.
- **Oktopus reads the history.** The trait reads the last 100 rows. A count of rows is not a count of tokens, and it does not know the conversation summary: with 60 turns and a summary of the turns 1 to 40, the trait starts at turn 11, and compaction then removes the turns 41 to 50, which no summary covers. `SupportConversationStore` extends the store of the SDK and reads the rows from the user row of the first turn that the newest summary does not cover, in one query. `SupportAgent::messages()` returns that history, so the trait reads nothing. `Conversation::$firstTurn` tells compaction and the summary where the history starts.
- **The server makes the conversation.** `StartConversation` writes the row with the user, the app (`channel`, a column that Oktopus adds, not null), and a title from the first 60 characters of the question. The id is a UUIDv7. The client gets it in `messageMetadata.conversationId` of the `start` part, and sends it with the next message. The `id` of `useChat` is not read. The SDK writes no conversation row on its own: `continues()` gives it the id.
- **No title from a model.** `ai.conversations.generate_title` is false. The default of the SDK asks a second model for each new title, from the prompt that the agent got: for the question "How much was my last trip?", `claude-haiku-5-5` read 196 tokens that start with the task line and `<request_context>`, and wrote "Last Trip Cost Inquiry". The context inspector has no row for that request, and the daily budget does not count it.
- **One run at a time.** `ConversationLock` is a cache lock for each conversation, with a lifetime of 120 seconds, above the worst case of a run. `StreamQuestion` takes it before it reads the history, and releases it when the stream ends: after the SDK stored the turn, after an error, and when the client closes the connection. A second request gets 409 `conversation_busy`.
- **The sequence of the checks.** An unknown conversation (404), a run in progress (409 `conversation_busy`), a trip of another user (404), a full conversation (409 `conversation_full`), the daily budget (429). A new conversation gets its row after the checks, so a refused question writes no row.
- **The summary leaves the request.** `StreamQuestion` puts `SummarizeConversationJob` on the AI queue after each turn. The job is unique for each conversation, and it asks `isDue()` with the stored history. A turn that starts before the summary is ready runs with the first stage of compaction.
- **One path.** The chat route, `support:conversation`, and the eval `conversation` run each turn with `StreamQuestion`. The runner holds no history: it starts a stored conversation, sends the id with each turn, makes the summary between two turns, and deletes the conversation after the run.

With the stored conversation, `layla-follow-up` passed each check in three eval runs of three (runs 58 to 60). Turn 2 started at 5,822 input tokens. `omar-long` on the stored path passed each check and cost $0.3331, against $0.3349 with the history in memory (eval run 56), with a cache rate of 79.2% against 78.2%. Before turn 25, the newest summary covered the turns 1 to 21: the turn read 6 rows of the 48 rows of its 24 earlier turns.

## Considered Options

- **The history of the body of `useChat`.** Rejected: each message of the client is text of the user, whatever its role says (Module 6). A client can write an assistant message that promises a refund.
- **The trait as it is, with 100 messages.** Rejected: its limit is a count of rows, and the history that it reads starts at a different turn than the summary. Compaction then removes turns that no summary covers. `SupportConversationStoreTest` shows the turns.
- **A higher count of messages.** Rejected: each turn then reads each row of the conversation to drop most of them again.
- **Own tables for the turns.** Rejected: the store of the SDK already holds the steps, a failed turn, and a pending approval (Module 19), and the transcript of the client reads the same rows (Module 9, Lesson 3).
- **An id that the client makes.** Rejected: the server then trusts a value of the client for a new row, and two clients can send the same id.
- **A title from a model.** Rejected: one more request for each conversation, which no report shows, made from the task line of Oktopus and not from the words of the rider.
- **A second request that waits for the lock.** Rejected: it holds an Octane worker for up to 100 seconds, and the rider has sent two questions.

## Consequences

- The client sends one message and one id. No earlier message of the body reaches the model.
- A turn reads the history one time, before the stream. The check of the context limit and the first step measure the same messages.
- A summary and the history agree on the number of each turn. The inspector records the characters that compaction removed from the history that it read: the turns that the summary covers are not read, so a conversation with a summary removes fewer characters than in Module 8 and sends the same messages.
- A conversation has one run at a time. A client that sends during a run gets 409 and sends again.
- A new conversation costs no request that is not the answer.
- The eval measures the path of the chat route. Each run writes a conversation and deletes it. The rows of the inspector stay.
- `conversation_summaries.conversation_id` has a foreign key: the summaries and their notes go with the conversation. The summaries of Module 8, which belonged to no stored conversation, were deleted by the migration.
- An upgrade of the SDK must keep the form of the rows that `SupportConversationStore` reads. `StoredRowFormTest` holds it.
- A client that closes the stream stops the run: the steps that ended are in the budget, and the SDK stores no turn. Module 9, Lesson 3 changes this.
- `LoadConversation` reads a conversation by its id, and does not ask whose conversation it is. Module 9, Lesson 2 adds the owner and the app to each entry point.
