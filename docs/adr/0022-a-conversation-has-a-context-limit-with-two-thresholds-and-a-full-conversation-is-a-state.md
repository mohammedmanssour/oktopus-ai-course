# A conversation has a context limit with two thresholds, and a full conversation is a state

A conversation is more than one question. The AI provider keeps no state between two turns, so each step of a turn sends the history again: each earlier prompt, each earlier answer, and each earlier tool result. A script of 25 turns of one rider (`omar-long`) started with a context of 4,811 input tokens and ended with 20,194. The conversation cost 533,430 input tokens and $1.13. The history was approximately 317,000 of these tokens: the same 25 turns without it cost approximately 216,000. Nothing in Oktopus named a maximum for the context of a step. The first limit that the rider reached was the daily token budget: the chat route answered 429 before turn 6, with a message about "today" and nothing about the conversation.

`SupportAgent` can continue a conversation: it implements `Conversational`, and `continues()` gives it a `Conversation` with the history. A conversation has a context limit, `support.conversations.context_limit`: the most input tokens of one step.

- **The limit comes from a cost.** A run has 5 steps at most, so one turn sends 5 times the limit at most. The limit is 12,000 tokens: one turn then sends 60,000 input tokens at most, which is the daily token budget of a user, and $0.12 at the price of the default model. The context window of the model is far above this number, and it is not the limit.
- **Two thresholds.** At the hard threshold, the limit, Oktopus refuses a new turn. At the soft threshold, `support.conversations.warn_at` (0.8 of the limit), the conversation continues, and the `finish` part of the stream has `conversation.isAlmostFull` true with the share of the limit that the context uses. A limit with one threshold stops the user without a warning.
- **The check runs before the stream.** `PrepareQuestion` refuses a turn whose first step is above the limit, after the trip check and before the budget check. A stream sends its status before the model answers, so a check after the start cannot give a status.
- **A full conversation is a state.** `ConversationFullException` renders 409 with the code `conversation_full` and a message that tells the user what to do: start a new conversation. It is not the 429 of the budget, which says "tomorrow".
- **The size before a request is an estimate.** The AI provider counts the tokens of a step after the step, and the SDK has no token count. `ContextEstimate` estimates the tokens from the characters of each part, with one ratio for text and one for tool results (`inspector.characters_per_token`), and a margin (`inspector.estimate_margin`). On the 43 steps of `omar-long`, the ratios 2.7 and 1.6 gave an error between 4.3% below and 3.0% above the real count, so the margin is 5%.
- **A run grows too.** A turn can start below the limit and pass it after a tool result. `LimitContext` is a middleware between `AnswerOnTheLastStep` and the context inspector. A step above the limit gets the tool choice "none" and one paragraph in its instructions: answer now, and say what you could not check. The answer of that run is not complete (`reached_context_limit`), and the row of the inspector marks the step.
- **The inspector records the conversation.** `context_steps` has `conversation_id` and `turn`, and `ContextSizes` separates the history from the current turn. `ai:context:conversation` prints a conversation turn by turn.

With the limit, `omar-long` got the warning after turn 6 and the state "conversation full" before turn 10. Its largest step was 11,897 input tokens.

## Considered Options

- **No limit, and the daily token budget as the only stop.** Rejected: it is the failure. The budget stops a day, not a conversation, and its message says nothing about the conversation. A user with a larger budget gets a conversation whose turns each cost more than the turn before.
- **A limit of messages.** Rejected: the SDK reads the last 100 messages of a stored conversation, and a message is not a size. One tool result of 1,700 characters is the size of forty short messages.
- **A limit of turns.** Rejected: a turn has one step or five, with no tool result or with three. The first 9 turns of `omar-long` filled the limit, and 9 questions without a tool fill a small part of it.
- **The context window of the model as the limit.** Rejected: the window is far above the size at which the cost and the daily budget stop a conversation. A limit that nothing reaches limits nothing.
- **A real token count before each turn.** Rejected for now: the token counting endpoint of the AI provider is one more request before each turn, on the path of each answer, and the SDK has no call for it. The estimate was at most 8.2% above the real count on the measured steps. A real count stays a check by hand.
- **Cut the oldest turns without a word.** Rejected: the assistant then forgets the first questions, and the user does not know it. Module 8, Lesson 2 makes the history smaller with rules for what can be lost.

## Consequences

- Each turn of a conversation has an estimate before it starts. The estimate can be wrong: it was between 3.3% and 8.2% above the real count with the margin. So a conversation can be full a little before the real limit, and never after it on the measured data.
- The ratios are measured values for one model and for English text. A different model, and a language such as Arabic, need a new measurement.
- A full conversation ends. The user starts a new one and loses the history of the old one. Module 8, Lessons 2 and 3 make the history smaller, so that a normal conversation does not reach the limit. Then the limit is a guard: for the conversation that cannot be made small, and for a user who fills the context on purpose.
- A limited step is still sent, so a step can be above the limit by what one step adds. No later step of the run makes the context larger.
- An answer of a limited run has `is_complete` false. The model had no tool in that step, also when it needed none.
- The limit is a configuration value with its calculation next to it. It changes with the step limit, the daily token budget, and the price of the model.
- Oktopus stores no conversation before Module 9. The history comes from the caller in the code: a conversation script that `support:conversation` and the eval `conversation` run. The chat route gets the history from the stored conversation in Module 9, and never from the body of the client.

## Note (ADR 0025)

Three things changed at the end of Module 8, after a conversation of 60 turns (`omar-60`) with compaction, the notes, and the prompt cache.

- **A limited step fits the limit by the estimate.** One step called `LookupTrip` 14 times. The guard limited the next step, but that step was still sent with each result: 15,588 input tokens against the limit of 12,000. `LimitContext` now gives the tool results of the step before the limited step one line in place of their text, the last result first, until the estimate is at or below the limit. The model answers from the results that stay, and it names the data that it could not read. The first run with this change sent 12,082 tokens in that step.
- **The estimate has a ratio for the conversation summary, and a margin of 10%.** With the two ratios and the margin of 5% of this decision, the estimate was below the real count in 29 of 113 steps of that run, by 7.8% at most. The block of a summary has more tokens for each character than the instructions, and the estimate does not count the id and the structure of a tool call. Measured on 293 steps of six conversations: with 2.0 characters for one token of the summary, the estimate without a margin was between 6.9% below and 7.4% above the real count. With the margin of 10%, it is above the real count in each measured step.
- **The kept tool results have a maximum of 3,000 characters, not 5,000 (ADR 0024).** With the new estimate, a conversation is full at approximately 11,000 real tokens. `omar-60` was then full before turn 56: the kept results of two pages of `ListTrips` were 4,317 characters (eval run 55).

Eval run 56 has the three changes: each case of the eval `conversation` passed each check. In `omar-60`, the estimate was 2.6% to 16.1% above the real count in each of 122 steps, and the largest step sent 11,521 tokens. In the limited step of turn 36, each of the 15 results got the line: 15 tool calls with their lines used approximately 1,800 real tokens, and the step had no room for a result.

The estimate is a guard with a price. It is approximately 10% above the real count, so a conversation is full before its real context reaches the limit. A team that needs that room counts the tokens of a step with the count endpoint of the AI provider, and pays one more request for each turn.

## Note (ADR 0034)

The limit is 14,500 since Module 11: 12,000 for the conversation, as this record calculates it, and 2,500 for the help articles of a question. With the articles in each prompt and a limit of 12,000, `omar-long` was full at turn 7 of 25. The conversation summary kept the history near the limit, and the articles of the next question went above it. An estimate that is made before the question is known now reserves the maximum of the block (`ContextLimit::estimateBeforeQuestion()`). One turn sends 72,500 input tokens at most.

## Note (ADR 0043)

The limit is 20,500 since Module 13, Lesson 3: 17,000 for the conversation, and 3,500 for the help articles of a turn, in the block and in the results of the search tool together. The start of a request grew to 9,265 estimated tokens for a rider, so the part of the conversation grew too. The relation "one turn at the limit sends the daily token budget at most" is replaced: with the prompt cache, one turn at the limit counts as less than half of the daily token budget (`BudgetTokens`). A fast test holds it.
