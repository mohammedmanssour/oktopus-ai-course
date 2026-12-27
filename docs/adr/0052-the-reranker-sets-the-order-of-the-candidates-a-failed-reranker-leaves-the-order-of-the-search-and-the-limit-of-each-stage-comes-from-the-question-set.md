# The reranker sets the order of the candidates, a failed reranker leaves the order of the search, and the limit of each stage comes from the question set

The first 20 chunks of the vector search, with no minimum similarity, hold the passage for each of the 61 questions with a passage of the groups `answered` and `long`. But the order is not good enough. An embedding model reads the chunk and the question at different times, and no model reads the two together:

- **A passage behind the block.** For the question of Majid about the time of a driver application, the passage is at position 10. The block had 8 chunks.
- **A passage below the minimum.** "How can I talk to a real person?" has the correct chunk at position 1, with the similarity 0.269. The minimum is 0.35, so the block was empty.
- **A block that hides the order.** For the question of Walid about his card, the correct chunk is at position 14. The block grew from 4 to 8 chunks for this type of case (ADR 0043).

The search of the help articles has two stages. The first stage collects candidates, and the reranker sets their order.

- **The first stage** gives 20 candidates with no minimum similarity. The access rule is in its query (ADR 0047), so the reranker never gets a text that the channel cannot read.
- **The reranker** is `rerank-3` of VoyageAI. It reads the question with each candidate: the title, the heading, and the content, as the embedding model does (ADR 0039).
- **The minimum score is 0.50.** It replaces the minimum similarity when the reranker worked. The limit of the caller comes last.
- **One place.** The reranker is in `SearchHelpArticleChunks`. So the block, the search tool, the rule of a cancelled trip, and the search page have one order.
- **A failed reranker is not an error for the user.** The result is the search with no reranker, with its minimum similarity, and a warning is in the log. The timeout is 3 seconds.
- **No request when it cannot help:** for zero candidates or one, after a failure of the embedding provider, and for a search with its own minimum similarity, which measures the first stage.
- **`RerankTexts` is the one way to the provider**, as `EmbedTexts` is for embeddings (ADR 0031). It names one provider and one model, checks the limits before the request and each index after it, and sets `truncation` to false. An architecture test holds the rule.
- **The scores are in the cache for 7 days.** The key is a hash of the model, the question, and the texts. The cache has numbers only.
- **The block has 4 chunks**, not 8.
- **The section of a source** is the section of the chunk with the best score.
- **The model, the candidates, and the minimum score are in the version** of the evals `retrieval` and `answers` when the reranker is on. A failed reranker is an error of a case, and not a score.

Measured on 2026-12-27 (93 chunks, 127 questions). The rule came before the runs:

1. The minimum score is the highest tested one that loses no passage of `answered` and `long`.
2. The block is the smallest one that loses no passage against 8 chunks, and no `source` in the eval `answers`.
3. The reranker is on only when the answers become better or cheaper.

The groups `answered` and `long`, and the empty results for `none` and `off`, with the minimum score 0.50 for a reranker:

| Search | Article at 1 (81) | Passage at 1 (61) | In the first 3 | In the first 4 | In the first 8 | Mean reciprocal rank | Empty (20) |
|---|---|---|---|---|---|---|---|
| Vector, minimum 0.35 | 68 | 45 | 57 | 58 | 59 | 0.833 | 10 |
| `rerank-3`, 10 candidates | 78 | 51 | 60 | 61 | 61 | 0.911 | 17 |
| **`rerank-3`, 20 candidates** | **77** | **51** | **60** | **61** | **61** | **0.911** | **17** |
| `rerank-3-lite`, 20 candidates | 74 | 50 | 59 | 60 | 61 | 0.895 | 17 |

The eval `answers`, 39 cases, one run of each setting:

| Setting | `source` | `answer_has` | `refuses` | Cost with an equal cache | Median time to the first text |
|---|---|---|---|---|---|
| No reranker, block of 8 (run 170) | 21 of 21 | 16 of 16 | 38 of 39 | $0.261 | 1.5 s |
| Reranker, block of 8 (run 185) | 21 of 21 | 16 of 16 | 38 of 39 | $0.244 | 1.8 s |
| **Reranker, block of 4 (run 186)** | **21 of 21** | **16 of 16** | **38 of 39** | **$0.223** | **2.1 s** |

- **The cost is calculated with an equal prompt cache** (ADR 0043). The bills were $0.278, $0.278, and $0.192: run 186 found more of its prompts in the cache. The reranker costs $0.000135 for a question on average, approximately $0.006 for a run. So the saving is approximately 12%.
- **The time is the price.** 127 requests one after the other: a median of 606 ms, 976 ms at the 95th percentile, and 1,209 ms at most.
- **The answers did not become better in this eval.** Run 170 passed each `source` check before the change. The gain of the answers is the smaller block. The gain of the search is in the first table.
- **The two known losses of a block of 4 (ADR 0043) are gone.** The article of `fadi-did-not-cancel` is at position 3, and the article of `walid-last-trip-money` at position 2. Each case passed 3 of 3 runs with a block of 4.
- **The passage moves up for 12 questions and down for 5.** The largest loss is `yusuf-refund-when`, from 2 to 4.
- **A score does not change with the other candidates.** 475 chunks were in the results with 10 and with 20 candidates, and the largest difference was 0.001.

## Considered Options

- **A larger block.** Rejected: 15 chunks cost 20% more than 8 (ADR 0043), and the order stays wrong.
- **`rerank-3-lite`.** Rejected: it loses one passage in the first 4, and the smaller price saves $0.00008 for each question. One question is not a proof that it is worse.
- **10 candidates.** Rejected, with no difference in the table. The chunk of Walid is at position 14, so 10 candidates cannot contain it.
- **The candidates of the two lists** (`hybrid_all`, ADR 0051). Rejected: the same passages, and no gain.
- **The minimum score 0.45.** It is the careful value: 13 empty blocks of 20, and one more passage of the group `follow_up`. Use it when a wrong empty block costs more than a near article.
- **The text model as a reranker.** Rejected: it writes output tokens, it needs a form for its result, and it makes the user wait longer.
- **`SimilaritySearch::rerank()` of the SDK.** Rejected: it changes the tool result only, with the default timeout of 30 seconds.
- **A reranker for the block only.** Rejected: the tool and the search page would have a different order.

## Consequences

- VoyageAI gets the question and the candidates. It already got the two for the embeddings.
- **The space of the minimum score is small.** The lowest score of a passage is 0.538. The value comes from the questions that measure it. Measure again when the articles or the model change.
- The score does not decide every refusal. The question of a driver about a payout has a chunk with 0.706, and no article answers it. The rules of ADR 0041 stay.
- **A failure costs quality.** With no reranker, the first 4 chunks hold the passage for 58 of 61 questions. With the keyword search only (ADR 0050), the first 4 have the correct article for 61 of 81 questions, against 65 in the first 8.
- The SDK makes a second attempt after a 429 or a 503 with `Retry-After` of 10 seconds or less, and it waits that time first. So the longest wait is above 3 seconds. Module 32 adds a circuit breaker.
- The search page shows only articles at or above the minimum score, so its list is often shorter. The field `similarity` is not the order of the list.
- `support:articles:measure` with a chunk size can use the reranker too: the reranker reads the text and needs no index.
- The budget of a turn stays 12 chunks and 3,500 tokens. Run 186 had 8 chunks and 1,601 tokens at most in one turn.
