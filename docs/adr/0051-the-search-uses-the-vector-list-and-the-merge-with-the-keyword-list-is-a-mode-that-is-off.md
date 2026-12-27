# The search uses the vector list, and the merge with the keyword list is a mode that is off

The usual advice is: a vector search cannot find an exact code, so run a keyword search too, and merge the two lists for each question. Oktopus has the two searches since ADR 0050. The advice has two parts, and the question set (ADR 0036) can measure each one.

- **The vector search finds the exact terms of Oktopus.** For 11 of the 12 questions of the group `exact`, the passage is at the first position. For the other one, it is at the second.
- **The usual merge makes the rank worse.** With equal votes, the passage moves down for 14 of 61 questions and up for 2.

The search uses the vector list only. The merge is a mode of the search, and the default mode does not have it.

- **The modes.** `support.articles.search.mode` is `vector` (the default), `hybrid_all` (the two searches for each question), or `hybrid_exact` (the keyword search only for a question with an exact term). A value that is not a mode is an error.
- **The merge reads positions.** `RankFusion` is reciprocal rank fusion: each list gives a chunk weight / (60 + position), and the points are added. A similarity and a `ts_rank_cd` have two scales, so their sum has no meaning. Equal points keep the sequence of the lists, with the vector list first.
- **20 chunks from each search**, for each limit. So the position of a chunk does not change with the limit of the caller, and the eval measures the order that the block gets.
- **Code finds the exact terms** (`ExactTerms`): a word with an underscore, or a text between quotation marks. The query is one phrase for each term. The terms come from the words of the user, not from a search question that a model wrote: a model can change a code.
- **The minimum similarity is for the vector list.** A chunk of the keyword list can have a lower similarity: the word is its evidence. Each chunk still has its real similarity, for the log and the eval.
- **An empty keyword list changes nothing.** The vector search is then the complete search, with its usual limit.
- **The access rule and the fallback are the same in each mode** (ADR 0047 and ADR 0050).
- **The mode is a part of the version** of the evals `retrieval` and `answers`.

Measured on 2026-12-27 (93 chunks, runs 179 to 181). The rule came before the runs: a mode that loses a passage in `answered` or `long` is not the default. Of the other modes, the one with the best `exact` is the default. With no gain, the default is `vector`.

The groups `answered` and `long`, and the empty results for `none` and `off`:

| Mode | Article at 1 | Passage at 1 | Passage in the first 4 | Passage in the first 8 | Mean reciprocal rank | Empty |
|---|---|---|---|---|---|---|
| `vector` | 68 of 81 | 45 of 61 | 58 | 59 | 0.833 | 10 of 20 |
| `hybrid_all` | 65 of 81 | 38 of 61 | 53 | 57 | 0.744 | 4 of 20 |
| `hybrid_exact` | 68 of 81 | 45 of 61 | 58 | 59 | 0.833 | 10 of 20 |

The group `exact`:

| Mode | Passage at 1 | Passage in the first 4 | Mean reciprocal rank |
|---|---|---|---|
| `vector` | 11 of 12 | 12 | 0.958 |
| `hybrid_all` | 11 of 12 | 12 | 0.944 |
| `hybrid_exact` | 11 of 12 | 12 | 0.938 |

- `hybrid_exact` changes one position in the group `exact`: the question about the category `driver_application` moves from 2 to 4. The phrase also finds each chunk with the words "driver application".
- `hybrid_all` has one gain: the group `follow_up` has the passage in the block for 5 of 9 questions, against 2. A follow-up question is below the minimum similarity, and the keyword list has no minimum. The search tool (ADR 0042) is the answer of Oktopus to these questions.
- The median time of a search with a cached vector is 3.1 ms with `vector`, 6.6 ms with `hybrid_all`, and 5.2 ms with `hybrid_exact` (200 searches).

## Considered Options

- **Keywords for each question, with equal votes.** Rejected by the measurement. A question is a sentence, and its common words give a weak list. The merge gives that list the vote of a strong list.
- **A smaller vote for the keyword list.** Rejected. With the weight 0.3, the passage is first for 44 of 61 questions and in the first 4 for 56, and the mean reciprocal rank is 0.813. The group `exact` gets 12 of 12. One question more there does not pay for the passages that the other groups lose. The value would also come from the questions that measure it.
- **AND between the words.** Rejected. It finds a chunk for 25 of the 127 questions only (ADR 0050). In a prototype, the mean reciprocal rank was 0.810.
- **A sum of the two scores.** Rejected: the scores have two scales, and the scale of `ts_rank_cd` changes with the question.
- **A sparse embedding.** Rejected: a second vector for each chunk and each question, for a failure that Oktopus does not have.
- **No merge code.** Rejected: an application with codes that have no meaning needs it, and the next measurement needs the code to run.

## Consequences

- The code of the merge has fast tests, and no user reaches it. Remove it when no decision needs it.
- Measure the modes again in two cases: an article gets a code with no meaning, such as `E-4471`, or the count of the articles grows much. A rare word then becomes more useful.
- The signs of an exact term have limits. A code with spaces, a code with a hyphen, and a message with no quotation marks have no sign. A code with a wrong letter matches no chunk. The vector search stays for them.
- Before `hybrid_all` is on, `LookupTrip` needs a check. It states a rule from the first chunks of its search (ADR 0044), and a keyword list can put a chunk of a different cancellation reason there.
- `support:articles:measure` with a chunk size uses the vector search in each mode, because its chunks are in memory and have no full-text index.
