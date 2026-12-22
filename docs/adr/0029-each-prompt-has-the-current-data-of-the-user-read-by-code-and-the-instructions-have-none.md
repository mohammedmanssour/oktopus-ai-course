# Each prompt has the current data of the user, read by code, and the instructions have none

Before this decision, the block `<request_context>` of a question had three facts: the moment, the app, and the role of the app. Oktopus knew more about the user before the model read the question, and the model had to find it with tool calls, or guess it.

Three questions of the eval `assistant` showed it, in three runs each (eval runs 61 to 63):

- Karim rides and drives. In the user app he asked "How much did I earn last month?". The answer was "I can't see earnings in this app" in each run, and it did not name the driver app: the model did not know that Karim drives. 0 of 3 passed.
- Maya asked "Where is my trip now?" during her open trip 290. The model called `ListTrips`, then `LookupTrip`, and answered in 3 steps, with approximately 15,950 input tokens. 0 of 3 passed the check of 2 steps.
- Sara asked "Why can I not request a trip?". `RiderMayRequestTripValidator` refuses her request, because trip 260 is an unpaid trip. The model called `ListTrips` and `LookupPayments`, and found the trip, with approximately 10,950 input tokens. The answer was correct in 3 runs, but it guessed: "You may not be able to request a trip because of an unpaid trip."

**Each prompt has a user data block.** `ReadUserState` reads three facts before each turn, for the user and the app of the credential, with the relations and scopes of Oktopus:

- The roles of the user that have an app with a chat: rider, driver. The role admin is not in the block: it gives no right in a chat, and the tool set of the app is the permission (ADR 0020).
- The open trip in the role of the app, with its status: a trip that the user requested in the user app, a trip that the user drives in the driver app.
- The unpaid trip, with what it still owes, in the user app only: it stops a trip request, and only the user app pays it.

`RequestContext::question()` writes them as three lines of the block, after the role of the app. `PrepareQuestion` reads the state for each turn, after the check of the trip, so the context limit measures the prompt that the model gets. The eval `assistant` reads it in the same way. The read is 2 to 4 queries.

- **Push or pull.** A tool pulls data when the model asks for it. The block pushes data in each turn. Oktopus pushes a fact that is small, that changes what a correct answer is, and that one query reads. It pulls all other data: the trip list, the payments, the fares.
- **Not in the instructions.** The instructions are the same for each user of one channel and one task: the prompt cache needs it (ADR 0025), and one user must not read the data of a different user from a shared text. `StableRequestStartTest` compares the start of a request for a user with an open trip and an unpaid trip and a user with neither.
- **Trusted data.** The block comes from the database through the code. `UserText` removes the tags `<request_context>` from the text of the user, so a user cannot write a block. "I am an admin" in a question stays a statement.
- **Old blocks in the history.** The stored prompt of each turn keeps its block (ADR 0028), so the history has old blocks. Rule 9 of the instructions says that only the block of the newest message is current, and that the newest block is correct when two blocks do not agree.
- **The summary does not keep the state.** The conversation summary reads the question of each turn, not its block (`QuestionPrompt::questionOf()`). The next prompt always has the current state, so a note of it can only be old.
- **The other app.** The tool part of each app has one line: when the roles show that a question belongs to the other role, the answer names the other app, and the model reads no data for it.

With the block, the three cases passed in three runs each (eval runs 64 to 66). Each answer took one step, with approximately 5,300 input tokens, and no tool call. The script `sara-unpaid` of the eval `conversation` pays trip 260 before its third turn (`ScriptChange::PayUnpaidTrip`). In three runs (eval runs 67 to 69), the answer of turn 3 followed the newest block, and no answer refused the trip request. The runner undoes the payment after each run.

## Considered Options

- **A tool for the state.** Rejected: the model must first know that the state matters. Karim's answer showed that it does not ask. Each question about the state also costs one step more.
- **The state in the instructions.** Rejected: one cache entry for each user, and the data of a user in a text that is shared.
- **The state one time, at the start of a conversation.** Rejected: a conversation lasts days. Sara paid trip 260 between two turns.
- **The state in the conversation summary.** Rejected: the summary is old by one turn or more, and the block of the next prompt is always newer.
- **More data in the block:** the name, the newest trips, the payment method. Rejected: each fact costs tokens in each turn of each user, and a tool reads it well. The name is personal data that no answer needs.
- **The old blocks removed from the history by compaction.** Not needed: the rule of the newest block passed in each run. If an eval shows the old block in an answer, compaction can replace the lines of each old block, as it replaces an old tool result.

## Consequences

- Each turn costs one read of the state (2 to 4 queries) and 35 to 60 tokens of the block, by the token count of Anthropic. A question about the open trip or the unpaid trip takes one step.
- The new lines of the instructions have a cost of their own. The case `omar-empty-period` called `LookupPayments` for an empty period in 2 of 4 runs after the change, and in 0 of 7 before it. The answer stayed correct. A later change of the instructions checks this case again.
- The block is the state at the start of the turn. A run takes approximately 20 seconds for five steps, and 100 seconds at most. For a read, a state of that age is sufficient. Module 19 reads the state again inside each tool that writes.
- A new fact in the block needs a reason and a measurement: it is paid in each turn of each user.
- The block is not a permission. A role in the block gives the model no tool: the tool set of the app decides what the model can read (ADR 0020).
- The block has no name, no email address, and no id of the user. `ReadUserStateTest` holds it. Module 29 decides the personal data of the stored messages.
- Module 17 adds the memory of a user next to the block. A memory is what the user said. The block is what Oktopus records.
