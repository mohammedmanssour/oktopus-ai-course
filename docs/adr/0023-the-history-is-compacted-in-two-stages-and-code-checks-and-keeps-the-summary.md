# The history is compacted in two stages, and code checks and keeps the summary

The context limit of a conversation (ADR 0022) stopped the script `omar-long` before turn 10. At that turn, the history was 47% of the input tokens: 26% messages of the earlier turns, and 21% tool results of the earlier turns. The data of the current question was 2%. So the history must be smaller, and it must keep what the next turns need.

The first try was a free summary. After each turn above 3,000 tokens of history, `claude-haiku-5-5` wrote "a short summary of this conversation", and the summary replaced each turn but the last four. The conversation reached turn 25. But each summary replaced the summary before it: the lifetime total of turn 1 was gone after one more summary, and the trip of turn 2 was gone by turn 19. At turn 20, "the final fare of the first trip I asked about" got trip 215 and 101.02 AED in place of trip 150 and 112.60 AED, in three eval runs of three. Nothing in the code compared a summary with the turns that it replaced.

`CompactConversation` is a middleware between `AnswerOnTheLastStep` and `LimitContext`. It compacts the history in two stages, in each step.

- **Stage 1: old tool results.** A tool result of a turn older than the kept turns gets one line in place of its text: "This tool result was removed to keep the conversation short. Call the tool again if you need its data." The tool call stays with its name and its arguments, so the model knows what it read and how to read it again. No model writes anything, so nothing is invented, and the stage costs no request.
- **Stage 2: a stored summary.** The newest row of `conversation_summaries` replaces the turns that it covers. It is the first message, a `SummaryMessage` between the tags `<conversation_summary>`, and rule 8 of the agent says that it is data.
- **The kept turns stay whole.** The newest turns of the history keep each word and each tool result (`support.conversations.keep_turns`, 3). The middleware never removes one message of a pair: it removes whole turns, or it changes the text of a result.
- **The check before the stream agrees with the first step.** `ContextLimit::estimate()` measures the history after the same compaction (`SupportAgent::compaction()`).

The summary has a form, and code checks it and keeps it.

- **A form.** `ConversationSummaryAgent` has structured output: `facts`, each one sentence with its exact values and its turn; `wishes`; `open_questions`; and `text`. The rules of the schema check the limits that the AI provider does not guarantee.
- **Code checks the values.** `CheckConversationSummary` finds each number of the summary that is not in the transcript or the stored record. A summary with such a number is not stored.
- **Code keeps the record.** The model writes the facts and the wishes of the new turns only. `SummarizeConversation` adds them after the stored ones in a new row. A model that rewrites a record drops items of it.
- **One request after a turn, not in a step.** `SummarizeConversation::isDue()` compares the estimate of the next first step with `summarize_at` (0.75) of the limit. The summary covers each turn before the kept turns that has no summary yet. `RunConversationScript` runs it between two turns. Module 9 puts it on the AI queue after a turn of the chat.
- **A failed summary does not stop the conversation.** A summary that is not valid, that has an invented value, or that fails at the AI provider is not stored. The log line has the conversation, the turn, and the reason, and no text. The next turn runs with stage 1, and the context limit stays the guard.
- **A small model, at the cost of Oktopus.** `summary_model` is `claude-haiku-5-5`. The summary uses no daily token budget.

With the two stages, `omar-long` reached turn 25 with the context at 8,815 input tokens at the start of turn 25, against 20,194 without compaction. It cost 386,683 input tokens and $0.85, and its 18 summaries cost $0.0108. In three eval runs, `omar-long` passed each check: 25 turns, and the six fact checks of the turns 20 to 25. `hassan-short` was sent unchanged in each run.

## Considered Options

- **No compaction, and the limit only.** Rejected: the conversation ends before turn 10, and the user loses its history.
- **Cut the oldest turns.** Rejected: it loses each fact of those turns. "The first trip I asked about" has no tool that reads it again.
- **A free summary after each turn.** Rejected: it is the failure. It kept the exact values of the newest turns. But a summary of a summary loses the older facts first, and a paragraph keeps no sequence.
- **A summary in each step, in the request.** Rejected: it adds a request before the first text of each step, and the start of the history changes in each step.
- **A summary of the tool results.** Rejected: a tool result is data that Oktopus can read again. A model that rewrites data can change a value. Stage 1 removes the result, and the tool reads it again.
- **The model rewrites the whole record in each summary.** Rejected after a run: the summary of the turns 1 to 10 had 32 facts, and the summary of the turns 1 to 11, written from it, had 2.
- **A larger model with a larger context limit.** Rejected: the limit comes from a cost (ADR 0022), not from the window of the model.

## Consequences

- A tool result older than the kept turns is not in the context. A turn that needs it calls the tool again, and pays for the call.
- A summary exists only after its turn ends. A turn that starts first runs with stage 1.
- A summary with an invented number is refused, and its tokens are paid. A lost value is found only by the eval, at the late turns of a script.
- The record of facts has no maximum. It grew by approximately 130 tokens for each summarized turn of `omar-long`, and at turn 24 it was 30% of the context. So the context stayed between 75% and 89% of the limit from turn 10, and the client warned the user from turn 10. Lesson 3 of Module 8 replaces the facts with notes that have a maximum.
- The facts and the wishes are only added to, and the line that names the turns is the last line. So the start of the block stays the same from one summary to the next.
- The summary holds the text of a user. It has the retention of the conversation (Module 9), and Module 29 decides what personal data it can keep.
- `context_steps` has `removed_characters` and `summary_through_turn`. `ai:context:conversation` shows them for each turn.
