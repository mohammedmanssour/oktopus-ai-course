# The search tool finds the missing part of a message, and the step that divides a message before the search is off

Code makes one search for each message, with the complete text (ADR 0034). A message can have two questions. Its vector is between the two subjects, and the reranker (ADR 0052) scores a chunk against the two questions together. So a chunk that answers one part can stay below the minimum score:

- "Can I pay in cash, and how do I change my email address?" finds two chunks about the email address. The chunk "Oktopus takes payments by card only." has the score 0.424, below the minimum of 0.50. For "Can I pay in cash?" alone, it has 0.553.
- **The answer was false, and no error was in the log.** "I do not have information about paying in cash."
- The block missed a part in 6 of the 14 messages of the group `two_part`. In 3 runs of these 6 messages, 7 of 18 answers were complete.
- `hit_at_k` passed for 15 of the 16 messages of the group, because one chunk of one accepted article is sufficient for it.

The search tool finds the missing part, and the step that divides a message before the search is off.

- **One line in the instructions of the search tool.** When the block answers only one question of the message, the model searches for the other one before it answers. It does not write that it has no information before it searched. The old text said "Do not call it with the words that the message already has". That rule stopped the correct search, so it now forbids only the complete text of the message.
- **The sub-question step is a switch**, `support.articles.sub_questions.enabled`. A small model writes one complete question for each part (`SubQuestionAgent`, `DivideQuestion`), and code makes one search for each (`RetrieveHelpArticles`).
- **The lists of the parts take turns** (`TurnsMerge`): the first chunk of each part, then the second of each part. `RankFusion` is for two searches of one question.
- **The step changes the search, and not the question.** The prompt keeps the words of the user. The parts select no audience: the channel does. For a message with one part, the search uses the text that it had.
- **Three parts at most.** Each part is one reranking request. All parts share one embedding request.
- **A failure never stops a question.** A timeout of 5 seconds, an error, a result that is not valid, and two equal parts give one search with the complete message, and one warning with no text of the user. When the search of one part fails, the other parts keep their chunks. A user at the daily token budget causes no request.
- **The block names a part with no chunk.** Without this line, the model cannot know that code searched for it. This is the only text of the small model in the prompt, and code cleans it as an attribute.
- **The block of a divided message has 4 chunks**, as each other block.
- **`hit_parts` and `source_parts`** are the fields that see a missing part, in the evals `retrieval` and `answers`. A failed division is an error of a case, and not a score.

Measured on 2026-12-28. The rule came before the runs: the step can be on only when it gives more complete answers than the line, or the same answers for less cost or less time. If the two are equal, the line stays alone.

The block, 14 messages of the group `two_part`:

| Search | `hit_parts` | Mean tokens of the block |
|---|---|---|
| The complete message, block of 4 (run 187) | 8 of 14 | 699 |
| The complete message, block of 8 (run 216) | 9 of 14 | |
| The step, block of 6 (run 199) | 13 of 14 | 1,119 |
| The step, block of 4 (runs 200 and 208) | 13 of 14 | 841 (run 200) |

The answers to the 6 messages whose block missed a part. A person read each answer:

| | Complete answers | Searches of the model | Cost of one answer, with an equal cache | Median time to the first text |
|---|---|---|---|---|
| Before (runs 188 to 190) | 7 of 18 | 0.50 | $0.0091 | 3.4 s |
| The line (runs 191 to 193, and 214) | 22 of 24 | 1.25 | $0.0104 | 5.4 s |
| The line and the step (runs 211 to 213, and 215) | 23 of 24 | 0.21 | $0.0090 | 6.0 s |

- **The step does not give more complete answers.** One answer of 24 is not a difference.
- **It is cheaper for these messages**: 14% less for each answer. The small model costs approximately $0.0001 for each message, and it is not in the table.
- **It is not faster.** The user waits for the small model, and then for one reranking request after the other. Some runs ran at the same time, so read the two times as equal.
- **It makes each message slower.** 159 requests to the small model had a median of 823 ms, 984 ms at the 95th percentile, and 1,070 ms at most. In the other groups of the question set, the model divided 5 of 127 messages. The other 122 wait and get nothing.
- **The rule permits the step, and it is off.** The rule compared the messages with two parts only. It did not count the time of the messages with one subject, and they are the most messages. This was a gap in the rule, and it was seen after the runs.
- **The step loses nothing in the other groups.** The groups `answered`, `long`, `none`, `off`, `exact`, and `follow_up` had the same scores.

The merge, with the parts that a person wrote, 14 messages:

| Merge | Each part in 2 chunks | In 3 | In 4 | In 6 |
|---|---|---|---|---|
| Reciprocal rank fusion | 10 | 13 | 14 | 14 |
| The highest score | 7 | 12 | 12 | 12 |
| **Turns** | **13** | **14** | **14** | **14** |

With 785 pairs of questions of the user app, a block of 4 had the two passages for 94.9% with turns, 86.1% with reciprocal rank fusion, and 79.2% with the highest score.

## Considered Options

- **A larger block.** Rejected: 8 chunks give 9 of 14. The missing chunk is below the minimum score, and not behind the limit.
- **A lower minimum score.** Rejected: many chunks that answer nothing have a score above 0.424. With a minimum of 0.45, 13 of 20 questions with no answer get an empty block, against 17 with 0.50 (ADR 0052).
- **`RankFusion` for the parts.** Rejected: a general chunk at position 10 in two lists gets 2/70 = 0.029, and the best chunk of one list gets 1/61 = 0.016.
- **The highest score.** Rejected: a part with high scores fills the block.
- **A division by code, at "and" or at a question mark.** Rejected: "He went through a red light and shouted at me" has one subject, and "How do I cancel and can I pay cash" has no question mark. Code can find a candidate for a division, and it cannot write the complete questions.
- **A division by the answering model.** This is the line. The model already read the message and the block, and it searches only when a part is missing.

## Consequences

- A complete answer depends on the decision of the model to search. 22 of 24 is a rate, not a guarantee. The two misses are the same message, about an old car.
- A message whose block misses a part waits approximately 2 seconds more than before. Before, the answer was fast and often false.
- The code of the step has fast tests, and no user reaches it. Measure it again with a condition in code that starts it only for a message that looks like it has two parts. Remove it when no decision needs it.
- When the mode `written` (ADR 0045) and the step are both on, the user waits for two small models, one after the other.
- With no search tool (the retrieval mode `block`, ADR 0046), the line is not in the instructions. The step is then the only way to find the missing part.
- The step can write a sub-question with a different meaning. The answer still comes from the words of the user.
- The small model does not write the same questions each time. For the message about an old car, the block missed the second part in most runs, and had it in run 215.
- Two parts that one article answers have one source, so `source_parts` cannot see a missing part there. An answer names two sources at most, so a message with three parts has the field `answer_has` in its place.
- `support:articles:measure` turns the step off for its own process.

## Note (ADR 0056)

The step has a condition now: only a message with a sign of two parts goes to the small model (`PartSigns`). It is still off. The six messages are 16% cheaper with it, and other messages with a sign wait and gain nothing.
