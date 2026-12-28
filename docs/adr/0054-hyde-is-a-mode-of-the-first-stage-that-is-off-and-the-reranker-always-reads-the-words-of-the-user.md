# HyDE is a mode of the first stage that is off, and the reranker always reads the words of the user

A message can have one word. For "cash?", "surge", and "abu dhabi?", the block of help articles is empty. A known technique for a short question is HyDE (hypothetical document embeddings): a small model writes a possible answer, and the search uses the vector of that answer. An answer looks more like a help article than a question does.

The search has two stages (ADR 0052). The first stage collects 20 candidates by vector. The reranker gives each candidate a score, and a chunk below 0.50 goes out. For the three messages, the first stage did not fail. The chunk with the answer was a candidate, and the minimum score removed it:

| Message | Position in the 20 candidates | Score |
|---|---|---|
| cash? | 10 | 0.428 |
| surge | 18 | 0.365 |
| abu dhabi? | 8 and 15 | 0.318 and 0.375 |

HyDE is a mode of the first stage, `support.articles.hyde.mode`, and the mode is `off`.

- **Three modes** (`HydeMode`): `off`, `replace` (the vector of the hypothetical answer), and `add` (the two vectors). In the mode `add`, `RankFusion` merges the two lists, because the two searches are for one question.
- **The reranker reads the words of the user** in each mode. The minimum score was measured with questions. A score for an invented text does not compare with it. The keyword search and the exact terms read the words of the user too.
- **The hypothetical answer goes to the embedding provider and nowhere else.** It is an invented rule. For "cash?", the model wrote that the user can pay in cash, and Oktopus takes cards only. The text is not in the prompt, in the log, or in a stored message. The eval `retrieval` stores it, because its questions are not from real users.
- **A failure never stops a question.** A timeout of 5 seconds, an error, and an empty text give the search with the question, and one warning with no text of the user. A user at the daily token budget causes no request.
- **A divided message (ADR 0053) gets no hypothetical answer.** Each part is already a complete question.
- **The vector has the purpose `Query`.** The purpose `Document` has a timeout of 30 seconds for the queue, and here a user waits.
- **`hit_candidates`** is a new field of the eval `retrieval`: the 20 candidates have the answer. It shows which of the two stages failed.

Measured on 2026-12-28. The rule came before the runs of the modes: a mode can be on only when it gains 2 messages or more in the group `short`, loses no passage in `answered` and `long`, and loses no empty block in `none` and `off`.

| Mode | Passage in the 20 candidates | Passage in the block | Mean reciprocal rank | Empty blocks for `none` and `off` | `short`, three runs |
|---|---|---|---|---|---|
| `off` (runs 219 and 220) | 61 of 61 | 61 of 61 | 0.911 | 17 of 20 | 7 of 10 |
| `replace` (runs 231, 233, 236, 240, 245, 247, and 248) | 60 of 61 | 60 of 61 | 0.903 | 17 of 20 | 7, 7, and 7 of 10 |
| `add` (runs 230, 234, 237, 241, 244, 246, and 249) | 61 of 61 | 61 of 61 | 0.911 | 17 of 20 | 7, 7, and 7 of 10 |

- **HyDE does what it promises, and it has no effect on the block.** With `replace`, "cash?" moved from position 10 to position 4, and "surge" from 18 to 3. The score of the reranker did not change.
- **It does not help the first stage alone.** The passage is first for 46 of 61 questions with the question, and for 39 with the hypothetical answer.
- **It loses a passage.** A driver asked about a driver application, in Arabic. The small model wrote about a trip request.
- **It makes each message slower.** 358 requests had a median of 1,279 ms, 1,606 ms at the 95th percentile, and 1,881 ms at most. One request costs approximately $0.0001.

## Considered Options

- **A complete question for a short message** (`SearchQuestionAgent`, ADR 0045), for the two stages. Not on: 8 of 10. It corrects "cash?", because the reranker gets a better question. One message is not a result, and each message would wait for the small model.
- **The hypothetical answer as the question of the reranker.** Rejected: the score then compares an invented rule with a real one.
- **The purpose `Document`.** Rejected for its timeout. In 20 candidates, the two purposes find 60 of 61 passages. In the first 4, `Document` finds 57 and `Query` finds 54. The question finds 59.
- **A lower minimum score.** Rejected in ADR 0052: questions with no answer then get chunks.
- **More candidates.** Rejected: the 20 candidates have each passage.
- **A hypothetical question for each chunk, at the ingestion.** Not measured. It also corrects the first stage, which does not fail.

## Consequences

- Three short messages still get an empty block. The search tool (ADR 0042) corrects some of them. In three runs, the answer to "cash?" was correct 3 times, and the answer to "surge" 1 time. For "abu dhabi?", the assistant said that it does not know if Oktopus serves the city. This is true: no article says it.
- The code has fast tests, and no user reaches it. Measure the modes again when `hit_candidates` falls for the groups `answered` or `long`. Possible causes are many more articles, or a different embedding model.
- When the reranker fails in the mode `replace`, the minimum similarity compares with the vector of an invented text. That minimum was measured with questions. Measure it again before the mode is on.
- With the mode `written` (ADR 0045), the user waits for two small models, one after the other.
- `support:articles:measure` turns HyDE off for its own process.
