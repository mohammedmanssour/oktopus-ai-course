# The search uses the words of the user, the search tool corrects a follow-up question, and a written search question is a mode that is off

Since ADR 0034, code searches the help articles before the prompt with the words of the newest message. A follow-up question often does not name its subject:

- **The block is empty.** After "What happens if my driver cancels?", a rider writes "And if I do it?". No chunk is above the minimum similarity. In the group `follow_up` of the question set, 7 of 8 follow-up questions get an empty block (run 155).
- **With no search tool, the assistant cannot answer.** It has the history, and it has no article. It refused in 9 of 12 follow-up questions, and it showed the expected source in 0 of 12.
- **With the search tool of ADR 0042, it answers.** The model reads the history and writes a query with the subject. The cost is one more step.

The search uses the words of the user, and the search tool corrects a follow-up question. `support.conversations.search_question.mode` can give the search a different text. Its default is `own`.

- **Three modes** (`SearchQuestionMode`): `own` is the words of the user. `joined` is the question of the turn before and the words of the user. `written` is one complete question that a small model writes (`SearchQuestionAgent`, `claude-haiku-5-5`).
- **The search question is for the search only.** The prompt keeps the words of the user in each mode. An error of the small model gives wrong articles, and never a changed question.
- **Code decides when a model is necessary.** The mode `written` makes a request for a message with a turn before it, and for a first message whose letters are mostly not Latin.
- **The small model reads little.** It gets the last 2 turns: the question of the user, and the answer without markers, cut at 800 characters. It gets no tool result, no help article, and no request context.
- **The gate.** The same result says if the message needs a help article. For "Thank you.", code does not search, and the block has a line that says so. The search tool stays open, so the model can correct a wrong "no".
- **It never stops a question.** A timeout of 5 seconds, an error of the AI provider, and a result that is not valid give the words of the user. The log has a warning with no text of the conversation.
- **The thinking of the small model is off.** With it on, a message in Arabic used 198 of the 200 output tokens to think, and the result was cut. Off, the requests took 0.8 to 1.4 seconds.
- **The access rule does not move.** The channel selects the audience of the search, not the text.
- **The budget.** The request is a cost of Oktopus and uses no daily token budget. A user at the budget causes no request.
- **The instructions follow the mode.** With `joined` or `written`, the part `rules-search-question` says that code searched with the subject of the conversation.

Measured on 2026-12-25 with `claude-sonnet-5-5`. The search alone, with the 12 cases of the group `follow_up` of the eval `retrieval`:

| | `own` (run 155) | `joined` (run 135) | `written` (runs 137 and 154) |
|---|---|---|---|
| `hit_at_1` | 3 of 10 | 5 of 10 | 8 and 7 of 10 |
| `hit_at_k` | 3 of 10 | 9 of 10 | 10 of 10 |
| `hit_passage` | 2 of 9 | 8 of 9 | 9 of 9 |
| `empty` (messages that need no article) | 1 of 2 | 0 of 2 | 2 of 2 |

The complete turn: the second turn of 4 conversations, 3 runs each (runs 138 to 152):

| Mode | Search tool | Expected source | Steps | Input tokens | Cost | Median time to the first text |
|---|---|---|---|---|---|---|
| `own` | Off | 0 of 12 | 1.50 | 11,141 | $0.0063 | 2.6 s |
| `joined` | Off | 12 of 12 | 1.42 | 12,377 | $0.0099 | 2.0 s |
| `written` | Off | 12 of 12 | 1.42 | 12,578 | $0.0104 | 3.9 s |
| `own` | On | 12 of 12 | 2.00 | 17,151 | $0.0105 | 4.6 s |
| `written` | On | 12 of 12 | 1.17 | 11,362 | $0.0100 | 3.8 s |

- The cost has no request of the small model. One such request has approximately 1,080 input tokens and 45 output tokens, and costs $0.00013.
- The five settings of runs 138 to 142 ran at the same time. Runs 143 to 152 ran one after the other. The sources are the same in the two groups.
- The search tool lost no source. So a written question adds no correct answer, and the default stays `own`.
- For 8 first questions in Arabic whose article exists, the correct article is in the first 3 with `own` and in the first 2 with `written` (runs 153 and 154). The passage of `majid-application-wait-ar` is in the block only with `written`.

## Considered Options

- **`joined` as the default.** Rejected: it needs no model, and it finds almost as much. It keeps the old subject. After "Thank you.", it loses a subject that is two turns back, and it gives a block to a message that needs none.
- **`written` as the default.** Rejected: with the search tool on, it gives the same sources for the same cost. It adds approximately 1 second to each message after the first one, also when the message names its subject. It is one more model that can be slow or not available.
- **The conversation summary as the query.** Rejected: a summary has many subjects, and it exists only after many turns.
- **The large model writes the search question.** Rejected: this is what the search tool does, and the tool runs only when it is necessary.
- **Replace the words of the user in the prompt too.** Rejected: an error of the small model then changes what the user asked.

## Consequences

- A correct answer to a follow-up question depends on the decision of the model to search. 12 of 12 is a rate, not a guarantee.
- A follow-up question that needs an article costs one step more.
- `written` is code that the default does not use. The fast tests cover it. Turn it on when the group `follow_up` of the eval `conversation` shows that the model does not search, or when the search tool is off. Remove it when no decision needs it.
- A question in a language that is not English keeps its rank with `own` (ADR 0042).
- Run the group `follow_up` of the evals `retrieval` and `conversation` again after a change of a model or of the search tool.
- The cost of an eval run does not count the small model. The context inspector records each of its requests.
