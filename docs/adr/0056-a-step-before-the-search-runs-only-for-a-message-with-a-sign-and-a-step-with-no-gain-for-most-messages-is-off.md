# A step before the search runs only for a message with a sign, and a step with no gain for most messages is off

ADRs 0053 to 0055 measured one step each: the sub-questions, HyDE, and the parent text. Each step was measured alone, and a user waits for all of them together. For the message "How do I pay it?", the first text came after 2.5 to 2.9 seconds with the steps off, and after 4.6 to 5.3 seconds with the steps on. The answer was correct in the two cases.

A step before the search has a condition in code, and it is on only when the gain is more than the time of all messages that start it.

- **`PartSigns` is the condition of the sub-question step.** A message has a sign when it has two question marks, or a second question after "and", "or", or a comma, or after the Arabic "و". Only such a message goes to the small model (`support.articles.sub_questions.only_with_signs`, on by default). The word "and" alone is no sign.
- **The sub-question step stays off** (`support.articles.sub_questions.enabled`). With the retrieval mode `block` (ADR 0046), the assistant has no search tool. The step is then the only way to find a missing part, so turn it on with that mode.
- **HyDE and the parent text stay off, with no condition.** They have no gain in a group, so no condition can select the messages that they help.
- **The reranking requests of the parts run one after the other.** The SDK has no way to send two at the same time.
- **The log line of an answer has the time of the block, and the time and the tokens of each step before it.** It has no text.
- **A test holds the most requests of one message before its answer**: two by default, and six with each step on (`StepsBeforeTheAnswerTest`).

Measured on 2026-12-29. The rule came before the answer runs: the step can be on only when the six messages with a missing part keep their complete answers and cost at least 10% less, and a message with no sign does not wait longer.

The search, 163 questions:

| Setting | Questions that pass | `hit_parts` | Messages that go to a small model |
|---|---|---|---|
| Today (run 279) | 141 | 16 of 22 | 0 |
| The sub-questions with the condition (runs 280 and 281) | 145 | 21 of 22 | 19 |
| The sub-questions, HyDE `add`, and the parent text `neighbours`, for each message (runs 282 to 290) | 145 | 21 of 22 | 163 |

The eval `answers`, 63 cases, one run of each setting at the same time:

| | Today (run 291) | The sub-questions with the condition (run 292) | All steps (run 297) |
|---|---|---|---|
| `source` | 44 of 45 | 45 of 45 | 45 of 45 |
| `source_parts` | 13 of 13 | 13 of 13 | 13 of 13 |
| `refuses` | 62 of 63 | 62 of 63 | 61 of 63 |
| Cost of one answer, with an equal cache | $0.0080 | $0.0079 | $0.0077 |
| Median time to the first text | 5.1 s | 5.3 s | 7.2 s |
| The slow 5% | 8.9 s | 10.1 s | 12.5 s |

Today against the sub-questions with the condition, by group:

| Messages | Complete answers | Cost of one answer | Median time to the first text |
|---|---|---|---|
| 6 whose block misses a part (runs 291, 293, 294 and 292, 295, 296) | 17 of 18 and 17 of 18 | $0.0107 and $0.0090 | 5.7 s and 5.5 s |
| 41 with no sign | Not read: the step does not run | $0.0069 and $0.0069 | 5.1 s and 4.5 s |
| 16 with a sign and a complete block | Not read: `source` and `refuses` pass for each one | $0.0099 and $0.0099 | 4.9 s and 8.0 s |

- **The rule permits the step, and it is off.** The rule did not name the third group. This was seen after the runs. Its messages wait a median of 1.0 second for the small model, and the block takes 1.9 seconds against 0.7. They gain nothing.
- **The rest of the difference is not explained.** The two causes are 2.1 of the 3.1 seconds, and this is one run.
- **The condition works.** No message without a sign waits, and the search has the same scores as with the step for each message.
- **The share of the groups is not the share of real users.** The eval has many messages with two parts, because the course wrote them.

All techniques of the retrieval, with the decision for each:

| Technique | Gain | Price | Decision |
|---|---|---|---|
| The vector search with chunks (ADR 0037) | The base of the block | One embedding request, below $0.000001 | On |
| The keyword search (ADR 0050) | A result when the embedding provider is down | No request | On, for that failure only |
| The merge of the two lists (ADR 0051) | None: 38 to 45 first places against 45 | One more query | Off |
| The reranker (ADR 0052) | The passage in the first 4 chunks for 61 of 61, against 58 | 0.6 s and $0.000135 | On |
| One line about a missing part (ADR 0053) | 22 of 24 complete answers, against 7 of 18 | One more search for such a message | On |
| The sub-questions (ADR 0053) | The same answers, 16% cheaper for 6 messages | 0.9 s, and one more reranking request for each part | Off, and on with the mode `block` |
| HyDE (ADR 0054) | None | 1.3 s for each message | Off |
| A block of 5 chunks (ADR 0055) | One more complete answer in the group `around` | 115 estimated tokens | On |
| The parent text (ADR 0055) | None above the block of 5 | 15 estimated tokens more than the block of 5 | Off |

## Considered Options

- **The step on, with the condition.** Rejected: it saves $0.0017 for a message with a missing part, and other messages wait 2 seconds or more.
- **A long message as a sign.** Rejected: many messages of the group `answered` are long and have one subject.
- **A small model as the condition.** Rejected: the condition is there to avoid the wait for a small model.
- **`Http::pool` for the reranking requests.** Two requests took approximately 0.9 seconds, against 1.6 one after the other. Rejected: it goes around the SDK, so it loses the fakes of the tests, the events, and the error classes.
- **The process driver of `Concurrency`.** Rejected: it starts the application again for each request, which took 0.2 seconds with no work, and the fakes of the tests do not exist in the new process.
- **Remove the code of the steps that are off.** Not now: the sub-questions have a use with the mode `block`. HyDE and the parent text have a condition for a new measurement in their records. Remove them when that condition is not probable.

## Consequences

- The person who wrote `PartSigns` could read the question set, so its scores there are too good. Read `help_articles_parts` in the log before you trust it with real messages.
- A message with two parts and no sign, such as "I forgot my password and my card expired. What do I do?", gets one search. The search tool finds a missing part.
- With the mode `block`, set `SUPPORT_ARTICLE_SUB_QUESTIONS=true` too. No code does this for you.
- A new step before the answer makes `StepsBeforeTheAnswerTest` fail. Change the number only with a measurement of the time.
