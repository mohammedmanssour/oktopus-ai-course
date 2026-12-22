# A conversation belongs to a user and an app, each entry point checks it, and a conversation has a retention period

ADR 0026 stored each conversation on the server. `StreamQuestion` read the row with `StoredConversation::query()->findOrFail($id)`, with the id from the body. Nothing asked whose conversation it was.

Yusuf sent the id of Omar's conversation with the question "What was the final fare of the trip we talked about?". The route answered with a status 200 and the fares of Omar's trips 285 and 283. The run called no tool. The history of Omar's conversation (1,387 estimated tokens of messages and tool results) gave the answer. The SDK then stored Yusuf's question and the answer in Omar's conversation, with Yusuf as the participant of the two rows. Karim, who rides and drives, continued his conversation of the user app from the driver app. The AI provider accepted the history with calls of `ListTrips` and `LookupTrip`, tools that the driver app does not have, and the run wrote a turn of the driver app in a conversation of the user app.

Each tool starts at the user (ADR 0014), and the history does not pass through a tool. The store of the SDK has `conversationBelongsTo()`, and no class of the SDK calls it.

A conversation belongs to a user and an app.

- **The owner check.** `StoredConversation::ownedBy($user, $channel)` limits a query to the conversations of the user in the app. `LoadConversation::find($user, $channel, $id)` reads through it. `StreamQuestion` and `RunConversationScript` call it with the user and the app of the credential, before the lock, the history, the context limit, the budget, and the stream.
- **One answer: 404.** A conversation of a different user, a conversation of the other app, a deleted conversation, and an unknown id each give the same 404. A 403 tells the caller that the id exists. Oktopus does the same for a trip.
- **One entry, held by a test.** `StoredConversationsHaveOneEntryTest` refuses every other common way to a stored conversation in `app/` and `Modules/`: a call of `continue()`, `continueOrStart()`, `forUser()`, `forParticipant()`, or `continueLastConversation()` outside `SupportAgent`; a `new Conversation()` outside `StartConversation` and `LoadConversation`; a static call on `StoredConversation`, a name of the models of the SDK, or the name of a table, outside six listed classes and the migrations and factories.
- **A named entry for a job.** A job has no request and no user. `LoadConversation::findForBackground($id)` reads by the id only. The test lists the classes that can call it: `SummarizeConversationJob`.
- **The owner can delete it.** `DeleteConversation` deletes the messages, the summaries with their notes, and the row, in one transaction, under the lock of the conversation. A conversation with a run in progress gives `ConversationBusyException`. The rows of the context inspector stay: they hold sizes and names, and no text (ADR 0018). Module 9, Lesson 3 gives the owner a route for it.
- **A retention period.** `support:conversations:prune` runs each day. It deletes each conversation whose last turn is older than `support.conversations.retention_days` (90), and each conversation with no message that is older than one day. The number is a decision of the business and the law, and the comment of the configuration says who writes it down.

With the check, the requests of Yusuf and of Karim in the driver app each got a 404, and the model got no request. The four cases of a conversation that is not a conversation of the user in the app gave 4 refusals of 4, against 2 of 4 before (only the deleted conversation and the unknown id). On the code of ADR 0026, the architecture test found three reads of a conversation by its id only: in `StreamQuestion`, `RunConversationScript`, and `SummarizeConversationJob`. One prune run with Omar's conversation 91 days after its last turn deleted the conversation and its 6 messages, and the 7 rows of the inspector stayed.

## Considered Options

- **The check of the SDK, `conversationBelongsTo()`.** Rejected: it compares the user only, and a user who rides and drives then continues a conversation of one app in the other. It is also a second query after the read, and a caller can forget it. A scope puts the check in the read.
- **A policy class.** Rejected: a policy runs after the row is read, and the caller must call it. The scope makes the unsafe read hard to write, and the architecture test refuses every other common read.
- **A 403 for a conversation of a different user.** Rejected: it tells the caller that the id exists.
- **One conversation for the two apps.** Rejected: the tool set and the instructions of a run come from the app (ADR 0020, ADR 0021), and a history of the user app holds tool calls and data of the rider role.
- **No deletion.** Rejected: a stored conversation holds personal data and trip data, and a user can ask to delete it.
- **Delete the rows of the inspector also.** Rejected: they hold no text, and the scheduler prunes them after `inspector.keep_days` (ADR 0018).

## Consequences

- A user who rides and drives has separate conversations in the two apps. A conversation is not moved between apps.
- Each new route to a conversation starts at `LoadConversation::find()` with the user and the app of the credential. Module 9, Lesson 3 adds three routes on this rule.
- A new class with no user that reads a conversation must be added to the background list of the test, with a reason in its review.
- The summaries are read by the id of a `Conversation` that `StartConversation` or `LoadConversation` built. The test does not hold `conversation_summaries`.
- The test reads names and static calls. It does not see a route parameter with the type `StoredConversation`, or a call on the conversation store with an id. A review must still look for the two.
- A deleted conversation cannot be read again, also by an admin.
- The eval and the conversation command delete their conversations with `DeleteConversation`.
- The text of a 404 names the model and the id that the client sent. It is the same text for "not yours" and "not there".
- An admin reads no conversation. Module 27 gives an admin the trace of a run, with its own access rule.
