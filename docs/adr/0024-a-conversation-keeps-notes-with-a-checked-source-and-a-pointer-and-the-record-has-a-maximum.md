# A conversation keeps notes with a checked source and a pointer, and the record has a maximum

The compaction of ADR 0023 kept the facts of the script `omar-long` for 25 turns. But its record of facts had no maximum. A script of 60 turns (`omar-60`) stopped before turn 36 with the state "conversation full". After 32 turns, the record had 37 facts and 8,232 characters, and it was 32% of the input tokens of turn 35. It grew by approximately 250 characters for each summarized turn.

The record also copied data that changes, and it did not say where a value came from. 28 of the 37 facts named a payment or a paid state: data that changes when a failed payment is retried. Most facts said "the assistant answered", also for a value that a tool read. The record had the same wish six times. A statement of the user and a value of a tool looked the same to code. In a test of the course, a rider wrote a refund amount that was false. The model refused it, and the summary wrote "the user claimed". But that label was text that a model wrote, and no code could check it.

A conversation note replaces the fact. Code checks its source, a note of data that can change keeps only its pointer, and the notes have a maximum.

- **A note has a source.** `ConversationSummaryAgent` writes each note with its turn, its source (`NoteSource`: tool, user, or assistant), and the tool for a note from a tool. `CheckConversationNotes` decides the source from the messages of the turn. A note from a tool must name a tool that the turn called, and each number of the note must be in the result or the arguments of one call. The note keeps that call as its pointer. A note that fails gets the source whose text has its numbers, the user first. Code never gives the source "tool" to a note that the model did not propose with it. A note with a number that no message of its turn has is dropped.
- **Only a value of a tool is a fact.** The block of the summary has groups by source, and each title has its rule (`ConversationNotes`). A note of the user is a statement: the model checks it with a tool, or it says that it cannot check it. A note of the assistant is what the assistant said. Rule 8 of `SupportAgent` tells the model to obey the titles.
- **A pointer in place of data that changes.** `StableFacts` names the tools whose data does not change: `LookupTrip` and `LookupDrivenTrip`, for a trip that ended. A note of another tool, or a note that names a payment, a paid state, or a status, keeps only its pointer, such as `ListTrips {"from":"2026-11-01","to":"2026-11-30"}`. The model calls the tool again when a question needs the data. Each tool of the module has its line in `StableFacts`, and a test fails for a tool without one.
- **The notes have a maximum.** `support.conversations.max_notes` is 15. Above it, the oldest notes go: the notes of the assistant first, because they are the text of a model; then the notes from a tool, which become pointers; then the notes of the user, because no tool can read them again. The pointers to one tool call are one line.
- **The kept turns have a maximum of tool results.** One turn of `omar-60` called `LookupTrip` 14 times, and the kept turns sent its results again: the next turn started at 133% of the limit. `CompactConversation` gives the one line to the results of the oldest kept turn first, above `support.conversations.max_kept_result_characters` (5,000). The results of the current turn always stay.
- **A wish is added one time.** `SummarizeConversation` adds a wish that the record does not have.

With these parts, `omar-60` reached turn 60. The block was between 3,556 and 4,889 characters from turn 15 to turn 57, and it grew by approximately 32 characters for each turn. The context of a first step stayed between 8,692 and 10,814 input tokens after turn 10. The run cost $2.47 with its 46 summaries. In three eval runs (50 to 52), `omar-60` passed each check of its turns: the facts of turns 1 to 6, asked again at turns 20 to 25 and 55 to 60. It failed `max_step_input_tokens` in each run. Turn 36 called `LookupTrip` 14 times in one step, and its second step was 14,488 to 15,514 input tokens. `LimitContext` permits a step above the limit by what one step adds (ADR 0022). `omar-long` passed each check, with 15.6% more input tokens than in run 46: its late turns read data again through pointers.

## Considered Options

- **The list of facts of ADR 0023 with a maximum count.** Rejected: a fact copies each value that the summary model selects. The 37 facts were 8,232 characters, and a maximum would drop old facts with their values and their sequence.
- **No values in the record, only pointers.** Rejected: a question such as "the first trip I asked about" needs the trip of a turn, and a stable value saves a tool call in each turn that needs it.
- **A second model that checks the source of each fact.** Rejected: the messages answer the question, and code reads them for no cost. A model check is a second guess.
- **Let the model decide which data is stable.** Rejected: the summary model wrote "fully paid" in 28 of 37 facts. A paid state is a value that changes, and a table in code can be reviewed.
- **A larger context limit.** Rejected: the limit comes from a cost (ADR 0022). A record without a maximum reaches each limit.
- **Remove the tool results of each kept turn.** Rejected: a follow-up question such as "and the one before it?" needs the result of the turn before. The maximum removes them only when one turn read much data.

## Consequences

- A turn that needs data of a pointer calls the tool again, and pays for the call. In `omar-60`, the late turns read most of their values again with a tool.
- A note of data that can change loses its values at once, also a total such as the lifetime total of the rider. The model reads it again.
- The check compares numbers. A note without a number passes for each source that its turn has. A note that copies a number of a tool into a wrong sentence passes as a note from a tool.
- The summary model writes many notes of the assistant: 42 of 105 in `omar-60`. They leave the block first.
- The pointers grow by one short line for each new tool call. A conversation of a few hundred turns reaches the limit again. The limit of ADR 0022 stays the guard.
- The notes are text about a user. They are deleted with the conversation (Module 9). Module 17 decides which notes become a memory.
- One step can still pass the context limit: one step with 14 tool calls added approximately 3,900 tokens of results. The case `omar-60` failed `max_step_input_tokens` for this reason. The note in ADR 0022 has the later change: a limited step now fits the limit by the estimate.
- `ai:eval --max-cost` now sets `evals.max_cost_per_run_usd` for its run, so a conversation eval checks the same limit inside a case.
