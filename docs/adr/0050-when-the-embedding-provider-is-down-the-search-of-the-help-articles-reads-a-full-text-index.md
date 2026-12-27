# When the embedding provider is down, the search of the help articles reads a full-text index

Since ADR 0033, each search of the help articles needs a vector of the question, and VoyageAI makes that vector. When VoyageAI fails or is too slow, the search page answers 503, and the block of a prompt has no article. The assistant then says "I cannot read the help articles now", but the text of the articles is in PostgreSQL, and PostgreSQL works. With the provider down, 0 of 81 questions of the groups `answered` and `long` have an article.

When the embedding provider is down, the search of the help articles reads a full-text index.

- **The index.** `help_article_chunks.search_vector` is a generated column: the words of the heading with the weight B, and the words of the content with the weight D, with the configuration `english`. It has a GIN index. PostgreSQL calculates it for each row, so it needs no backfill and no new ingestion.
- **One place.** `SearchHelpArticleChunks` calls `SearchHelpArticleChunksByKeyword` after `AiProviderUnavailableException` or `AiProviderTimeoutException`. So the search page, the block, and the search tool get the fallback. A vector search that works, also with no result, makes no keyword search.
- **One word is sufficient.** The query connects the words with OR, and `ts_rank_cd` with the normalization 1 orders the chunks. Two chunks with an equal rank have the sequence of their article and their position.
- **The text of a user is not a query.** PostgreSQL reads the words with `to_tsvector()`, and the query is made from those words. The text is a binding.
- **The access rule is the same.** The keyword query reads through `readableIn()` (ADR 0047), and `ChunksAreReadThroughTheAudienceTest` requires it.
- **The result names its origin** (`ChunkSearchOrigin`). A chunk of the keyword search has no similarity: null in the response of the search page. The place in the list is the rank.
- **The model knows it.** The status is `keywords_only`, and a line above the articles says that the text can be about a different subject.
- **An empty fallback is a failure.** When no chunk has a word of the question, the search fails as before: 503. An empty list would say that no article exists.
- **Code states no rule from a keyword result.** For a cancelled trip, `LookupTrip` adds chunks under the line "The help articles have these rules for a trip with this cancellation reason" (ADR 0044). With keywords only, it adds none: for two of the three reasons, the first chunk is of a different article.
- **An eval does not score a fallback.** A case of the eval `retrieval` that the keyword search answered is a provider error. The eval `answers` stores the status of the retrieval of each case.
- **One warning for each fallback**, with the channel, the exception class, and the count of the chunks. It has no text of the user.

Measured on 2026-12-27, with a wrong API key and an empty cache (93 chunks, limit 8):

| | Vector search | Provider down, before | Provider down, after |
|---|---|---|---|
| Correct article in the first 8 chunks | 80 of 81 | 0 of 81 | 65 of 81 |
| Passage in the first 8 chunks | 59 of 61 | 0 of 61 | 42 of 61 |
| Questions of `none` and `off` that get a chunk | 10 of 20 | 0 of 20 | 16 of 20 |

- With no Arabic text in the question, 63 of 71 questions find the article. With Arabic text, 2 of 10.
- The eval `answers` with the provider down, one run of each group: `source` 6 of 8 for `answered` (run 175), and 5 of 5 for `long` (run 174). `refuses` is 13 of 15 for `none` (run 178), against 14 of 15 with the provider up (run 170). In one of the two failures, the keyword search found nothing for an Arabic question, and the model said that it cannot read the articles. The other case also failed in run 170.
- The keyword query has a median of 0.43 ms (200 queries).

## Considered Options

- **A second embedding provider.** Rejected: a vector of one model has no meaning next to a vector of a different model. Each chunk would need two vectors, and each ingestion two requests.
- **`ilike`.** Rejected: "cancelled" does not find "cancels", and it gives no rank.
- **AND between the words.** Rejected: 25 of the 127 questions of the set find a chunk with AND, and 112 with OR.
- **A trigram index (`pg_trgm`).** Rejected: it finds a word with a wrong letter, but it does not know the forms of a word. The failure here is a missing provider, not a wrong letter.
- **An outside search engine.** Rejected: one more service that can fail, and one more copy of the access rule, for 93 chunks.
- **The title in the index.** Rejected: the title is in a different table, and a generated column reads its own row only. In a prototype, the correct article was first for 42 of 81 questions with the title, and for 42 without it.
- **The two searches together, always.** Not in this decision. It changes the search that works, so it needs its own measurement.

## Consequences

- `similarity` can be null in the response of `GET support/articles`. A client that calculates with it must expect null.
- A user with a question in Arabic mostly gets the 503, and the assistant says that it cannot read the articles. The articles are in English.
- The user still waits for the provider before the fallback: 5 seconds at most (ADR 0033).
- During an outage, more questions that no article answers get a near chunk. The rules for a refusal (ADR 0041) must hold.
- A count of the warning shows an outage. Without it, the fallback hides the outage from the team.
- The fallback needs PostgreSQL only. When PostgreSQL is down, no part of Oktopus works.

## Note (ADR 0051)

The two searches together are measured now. They are a mode of the search, and the mode is off. The fallback works in each mode.
