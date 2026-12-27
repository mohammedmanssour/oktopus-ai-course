# One turn has one budget of chunks for the block and the search tool, with no chunk two times, and the number and the order of the chunks come from the eval

Since ADR 0042, the chunks of a turn come from two places: the block of the prompt, and the results of the search tool. Each place had its own limit, and nothing counted the turn:

- **The model got a chunk two times.** Rania asks "Why did my last trip end? Was it my mistake?". Her block has 4 chunks. The search of the model found 4 chunks, and 1 of them was in the block: 84 of 755 estimated tokens. Nothing prevented a search that repeats each chunk of the block.
- **The maximum of a turn was three times the maximum of the block.** The block and each of two searches could have 2,500 estimated tokens: 7,500. The context limit of a conversation reserved 2,500.
- **The start of a request grew.** With the search tool, it is 9,265 estimated tokens for a rider. The context limit of 14,500 left little room for the history.
- **The number and the order of the chunks were not measured with answers.** The limit of 4 came from the hit rate, which uses no text model.

One turn has one budget of chunks for the block and the search tool, with no chunk two times, and the number and the order of the chunks come from the eval.

- **The budget.** `support.articles.turn.max_chunks` is 12, and `support.articles.turn.max_tokens` is 3,500 estimated tokens. `TurnChunks` holds it: it is the one object that knows the block and each search.
- **No chunk two times.** A search does not return a chunk that the turn has. Its result names the article and says that the text is above. No other chunk takes its place.
- **A chunk above the budget is left out whole.** The next chunk gets its chance, as in the block. The result says how many were left out, and it tells the model not to search again.
- **The block has 8 chunks, and it leaves room.** `support.articles.context.limit` is 8, and `support.articles.context.max_tokens` stays 2,500. The largest block of the 110 questions of the two question sets has 2,246 tokens. So a search has 1,254 tokens of room or more. A test holds that the block is smaller than the budget.
- **The context limit is 20,500:** 17,000 for the conversation, and 3,500 for the budget of a turn. An estimate before the question is known reserves the budget (`RetrieveHelpArticles::reservedTokens()`).
- **The order is a setting,** `support.articles.context.order` (`ChunkOrder`): `article`, `best_first`, or `best_last`. The value is `article`.
- **A setting is a part of the version of a run.** The eval `answers` puts the limits, the order, and the budget in its version, and it stores the chunks of each turn by their place.
- **The log.** The line of an answer has `help_article_tokens`, `help_article_chunks_repeated`, and `help_article_chunks_left_out`.

The table, on 2026-12-25, with `claude-sonnet-5-5`: the 36 cases of the groups `answered`, `long`, `data`, `unseen`, and `none` of the eval `answers`, one run of each setting (runs 85 to 108). The budget was off for the table.

| Limit | Order | `source` | `answer_has` | `refuses` | Mean input tokens | Cost with an equal cache |
|---|---|---|---|---|---|---|
| 2 | article | 18 of 21 | 14 of 15 | 34 of 36 | 14,089 | $0.213 |
| 4 | article | 19 of 21 | 15 of 15 | 35 of 36 | 13,948 | $0.239 |
| 4 | best first | 20 of 21 | 15 of 15 | 35 of 36 | 13,747 | $0.241 |
| 4 | best last | 20 of 21 | 15 of 15 | 35 of 36 | 13,992 | $0.240 |
| **8** | **article** | **20 of 21** | **15 of 15** | **35 of 36** | **13,773** | **$0.250** |
| 15 | article | 21 of 21 | 15 of 15 | 35 of 36 | 15,050 | $0.299 |
| 15 | best first | 21 of 21 | 15 of 15 | 34 of 36 | 14,594 | $0.308 |
| 15 | best last | 21 of 21 | 15 of 15 | 35 of 36 | 14,591 | $0.301 |

- **The cost is calculated with an equal prompt cache.** The runs ran one after the other, and a later run found a prompt in the cache that an earlier run had written. The bill of the limit 4 was $0.255 and of the limit 8 $0.228: by the bill, 8 chunks cost less than 4. The column counts the start of each request as read, and the rest of each first step as written.
- **The order shows no effect that these runs can prove.** At the limit 4, `article` failed two cases and each other order failed one. Each order failed `fadi-did-not-cancel`, in a run where the model did not search. The second failure of `article` is `walid-last-trip-money`: the model searched for it with the two other orders and not with `article`, and it searched for that case in 4 of 9 runs with a limit of 4. At the limit 15, each order passed 21 of 21. The groups `answered` and `long` have 13 blocks of three or more chunks. In 11 to 13 of them, the best chunk is in the first or the last third of the text, with each order. So the table says little about a chunk in the middle.
- **4 had two known losses, and 8 has one.** The article of `fadi-did-not-cancel` is at rank 7. With a limit of 4, the model must search, and the block holds a near article. It searched in 0 of 9 runs, and the case failed in each of them. With 8 and 15, the article is in the block, and the case passed 5 of 5. The case `walid-last-trip-money` has the same cause: the model searched in 4 of 9 runs with a limit of 4. With 8, it searched in 0 of 2 runs, and the case failed. It passed with 15.
- **The selected values.** Run 111: `source` 20 of 21 (Walid's case, no search), `answer_has` 16 of 16, `refuses` 38 of 39, and no chunk two times. 3 cases searched, against 5 with a limit of 4: the block of 8 has the article of Malik's case. The eval `assistant` (run 112): `tools` 19 of 19, and 17 of 24 cases passed, against 18 before. Each of the 7 failures is `max_words`.
- **The script `omar-long`:** 25 of 25 turns, a largest step of 13,986 input tokens, and $0.45. With the limit of 14,500, the same tokens are at or above the soft threshold from turn 4, in 21 of 25 turns. With 20,500, no turn is above it.

## Considered Options

- **A limit for each place only.** Rejected: it is the failure. Each new way to retrieve adds its own maximum to the same context.
- **A larger block and no tool.** Rejected: a block of 8 costs 5% more for each question, and Rania's article is not in it. A block of 15 costs 25% more, and Rania still needs a search.
- **A block of 4 with the tool.** Rejected: it loses Fadi's case in each run, and 8 repairs it for 5% more cost of each question. 8 does not repair Walid's case. Module 15 changes the rank of the chunks. The limit is measured again there.
- **The best chunk last, next to the question.** Rejected: it gained nothing, and the tags of an article can be there two times.
- **A new chunk in the place of a repeated one.** Rejected: the search then gives chunks of a lower rank, and the turn pays for them.
- **The similarity of each chunk in the block.** Rejected: a near chunk has a high similarity too (ADR 0041), so the number tells the model nothing that it can use.
- **A shorter form of a chunk in later steps.** Rejected: it changes text that the prompt cache holds, and a rule that is cut can be wrong.

## Consequences

- A second search can return fewer chunks than its limit, or no text. The log counts the chunks that were left out.
- The saving is small today. In Rania's turn, the last step has 27 fewer input tokens of 9,433. The budget is a maximum: it stops a turn from growing with each new way to retrieve.
- The context limit follows the budget. Change the two values together.
- One turn sends 102,500 input tokens at most (5 steps of 20,500): $0.205 with no prompt cache. With the cache, a turn at the limit counts as 29,725 tokens of the daily token budget of 60,000.
- `omar-long` still asks for a summary after 22 of 25 turns. The higher limit did not change this. The summaries cost $0.0115.
- A change of a setting needs a new run of the eval. The version of the run names the settings.
- The evals `assistant` and `conversation` use the same settings, and their version does not name them yet.
- Module 15 changes the rank and measures the limit again. Module 16 adds the parent section of a chunk inside the same budget.

## Note (ADR 0052)

The rank is better since the reranker, so the limit was measured again. The block has 4 chunks. The two known losses of a block of 4 passed 3 of 3 runs. The budget of a turn did not change.
