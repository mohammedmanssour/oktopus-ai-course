# A help article is divided into chunks by a queued ingestion pipeline, and the search and the prompt read chunks

Each help article had one vector, a column of its row (ADR 0032), and the prompt of a question got whole articles (ADR 0034). The question set measured the result for the questions about one part of a long article (ADR 0036, the group `long`, run 91):

- The long article was the first article of the block for 8 of 14 questions. One vector is made from each subject of the article, so a short article about a near subject was nearer to the question.
- "How much did one minute cost before the prices changed in October?" needs one row of one table. The block held the whole tariff article: 1,316 estimated tokens, in each step of the turn. The mean block of the group had 2,192 estimated tokens.
- 4 articles did not fit the maximum of the block, and they were left out whole.
- An article above the maximum input of the embedding model got no vector, and it was out of the search.
- One job embedded all articles. One slow or failed request held each article.

A help article is divided into chunks by a queued ingestion pipeline, and the search and the prompt read chunks.

- **A chunk.** A part of the text of an article with its own vector. The chunk is the unit of the search and of the prompt. The article stays the unit of the access rule and of the source of an answer (ADR 0035).
- **The table.** `help_article_chunks` has one row for each chunk: the article (a foreign key that deletes the chunks with their article), the position in the article, the content, the audience, the vector (`vector(1024)`, HNSW index with the cosine distance), the embedding model, and `article_hash`, the content hash of the article that the chunk came from. An article has one chunk at each position.
- **The vector of the article goes.** A migration drops `embedding`, `embedding_model`, `embedded_hash`, and `embedded_at` from `help_articles`. One search has one index.
- **Ingestion has five stages.** `IngestHelpArticle` runs them for one article: load (the row that the import wrote), clean (`CleanText`), chunk (the `Chunker` of the container), embed (`EmbedTexts`, one request for the chunks of one article), and store. Each vector exists before the first write, so an error of the AI provider writes nothing.
- **The clean stage.** One Unicode form, one form of line end, no HTML comment, no character that cannot be seen, and one empty line between two blocks. The Markdown marks stay.
- **The first chunker counts characters.** `FixedSizeChunker` makes chunks of 1,000 characters at most, with an overlap of 200, and it cuts no word. It is behind the interface `Chunker`, with its settings in `support.articles.chunks`.
- **The store stage writes by position.** Each chunk is written by its article and its position (`updateOrCreate`), only when the content hash of the article is still the hash that the load stage read.
- **One job for each article.** `IngestHelpArticleJob` runs on the AI queue, unique for its article. `support:articles:import` dispatches one job for each article that has no current chunks. `support:articles:ingest` runs the ingestion now, or on the queue with `--queue`. `support:articles:embed`, `EmbedHelpArticles`, and `EmbedHelpArticlesJob` are deleted.
- **A rate limit.** The jobs share the limit `help-article-ingestion`: `support.articles.chunks.requests_per_minute` jobs start in one minute, 300 by default. VoyageAI gives an account with a payment method 2,000 requests in one minute for `voyage-4` (read on 2026-12-23), and the searches of the users share that limit. A job above the limit goes back to the queue with no request.
- **A wait is not a failed try.** The queue counts each return of a job as a try. So the job has `maxExceptions` 4 and a `retryUntil()` of one hour, in place of `tries` 4. An error of the AI provider gets three more tries after 30, 120, and 600 seconds (ADR 0017).
- **Current chunks.** An article has current chunks when a chunk has the content hash of the article and the current embedding model. `support:articles:status` counts these articles, names the others, and fails when one has no current chunks.
- **The audience is a column of the chunk.** `SearchHelpArticleChunks` is the one vector search. Its SQL query has the audience filter (`readableIn`), the current embedding model (`searchable`), and the minimum similarity. The architecture test `ChunksAreReadThroughTheAudienceTest` permits a query of chunks only in a list of classes.
- **The search page returns articles.** `SearchHelpArticles` reads 4 chunks for each article of its limit and keeps the best chunk of each article. The response of `GET support/articles` has the same form as before.
- **The prompt gets chunks.** `RetrieveHelpArticles` takes `support.articles.context.limit` chunks, 5 by default, inside the maximum of estimated tokens. `HelpArticlesBlock` writes the chunks of one article between one pair of `<help_article>` tags, in the sequence of the article, with a line `[...]` between two chunks. The source marker and the line of an earlier turn do not change.
- **The eval reads the articles of the chunks.** `hit_at_1` and `hit_at_k` of the eval `retrieval` pass when a chunk of the block came from an accepted article. A stored result has each chunk with its slug, its position, and its similarity. The version of a run holds the name and the settings of the chunker.

The runs, on 2026-12-24, with `voyage-4`, 1,024 dimensions, and the question set of 94 questions:

- The ingestion of the 36 articles made 67 chunks in 36 requests: 12,572 tokens, $0.00075. With one worker, it took 24.0 seconds. With Horizon, which started more workers during the run, it took 12.7 seconds.
- Run 92 (minimum 0.30, limit 5 chunks) against runs 83 and 91 (whole articles, limit 3). The group `long`: `hit_at_1` 14 of 14 (before: 8), `hit_at_k` 14 of 14. The group `answered`: `hit_at_1` 57 of 66 (before: 54), `hit_at_k` 65 of 66 (before: 63). No chunk was left out of a block (before: 7 articles). The group `none`: 3 of 9 empty blocks (before: 4).
- The minimum similarity, measured again with `support:articles:measure`: 0.35 loses no question of the 80 that an article answers, and it gives 9 of 14 empty blocks in the groups `none` and `off`, against 7 at 0.30. 0.40 loses 5 questions. With whole articles, 0.35 lost 4 questions (ADR 0036). The chunk that answers a question is nearer to it than its whole article was. The minimum is now 0.35.
- Run 93 (minimum 0.35, the selection). The mean block: 1,536 estimated tokens for the group `long` (before: 2,192), and 1,447 for the group `answered` (before: 1,509). The block of the question about the price of one minute has 2 chunks and 856 estimated tokens (before: 1,316).
- The eval `answers` on the 5 cases of the group `long` (run 94 against run 86): 5 of 5, and 35,079 input tokens against 37,497 (-6.4%).
- The eval `assistant` (run 95 against run 79): 19 of 24 in the two runs, and 317,916 input tokens against 322,410 (-1.4%). Each failed check is a format check (`max_words` and `plain_text`).

## Considered Options

- **One vector for each article, and a larger block.** Rejected: the rank of a long article stays low, and each question pays for whole articles in each step.
- **A cut of an article at the maximum of the block.** Rejected: the prompt gets the start of the article, and the answer is often in a later part.
- **Chunks made at the moment of the question.** Rejected: each question would pay the embedding of each candidate article and wait for it.
- **One job for all articles.** Rejected: it fails as one, and one slow article holds the others.
- **One job for each stage, in a chain, or a batch of the bus.** Rejected for now: an article is small, and one request embeds its chunks. A stage that fails makes the job fail, and the retry starts the article again. Module 23 builds a pipeline with stages and a point to continue from.
- **A table `chunks` for each type of document, with a type column.** Rejected: only help articles are divided, and the tables of the Support module name their subject.
- **The vector of the article as a second signal next to the chunks.** Rejected: nothing measures a gain, and two indexes can disagree.
- **The audience of a chunk by a join with its article.** Rejected: the filter and the vector search then read two tables, and a query that forgets the join returns each chunk.
- **A changed article out of the search until its new chunks are written, as in ADR 0032.** Rejected: with chunks, a question about that article gets the near chunks of other articles, and Module 11 measured that the assistant then answers from them. The chunks of the old text stay, and `support:articles:status` names the article.
- **The structure chunker first.** Rejected: the fixed size is the chunker that a team writes first, and its failures are measured before they are corrected.

## Consequences

- The four vector columns of `help_articles` are gone. ADR 0032 has a note.
- A deploy with this change runs the migrations and then `support:articles:import`. No article is in the search until its job ran: 13 to 24 seconds for the 36 articles.
- A changed article answers from the chunks of its old text until its job ends. When the provider is down, that is the time of the outage. `support:articles:status` fails for that time, so a monitor sees it.
- The store stage does not delete. An article that gets shorter keeps the chunks at its last positions, with the old text and a vector of the current model, and the search can find them. Module 12, Lesson 4 replaces the chunks of an article in one transaction.
- The store stage writes row by row, with no transaction. A job that fails between two rows leaves chunks of two texts. Module 12, Lesson 4 corrects it.
- Each ingestion sends each chunk of the article to the provider again, also a chunk whose text did not change. For the 36 articles, that is 12,572 tokens. Module 12, Lesson 4 sends only new text.
- The chunker knows nothing about Markdown. A chunk can start in the middle of a table: the chunks of `a-refused-payment`, `accept-a-trip-request`, and `how-a-tariff-makes-a-fare` have rows of a table with no header row. Module 12, Lesson 2 writes a chunker that follows the structure.
- A chunk does not hold the title of its article or the heading above it. Module 12, Lesson 3 adds them to the embedded text, and it measures the chunk size.
- The block is not smaller for each question. A question that short articles answer gets 5 chunks of 3 or 4 articles: the first step of the script `rania-cancel-follow-up` had 7,180 input tokens, against 6,812 with whole articles. The limit of 5 chunks and the maximum of 2,500 tokens are start values. Module 12, Lesson 3 measures them.
- The hit rate reads the article of a chunk. A hit does not say that the block has the part of the article that answers the question. Module 12, Lesson 2 adds that check.
- Each stored score of the eval `retrieval` before run 92 is a score of whole articles. Compare only runs of one version.
- With 67 rows, PostgreSQL reads each chunk and does not use the HNSW index. When the table grows, read the plan of the query: an approximate index with a filter can return fewer rows than the limit.
- The text of each article goes to VoyageAI in parts, also the admin policies.

## Note (ADR 0038)

Since Module 12, Lesson 2, the chunker of the container is `MarkdownChunker`, not `FixedSizeChunker`. It cuts between the blocks of the Markdown, and its chunks have no overlap. Its one setting is `support.articles.chunks.max_tokens`: the settings `size` and `overlap` are gone. `FixedSizeChunker` stays in the code for a comparison. The eval `retrieval` has the field `hit_passage`: one chunk of the block holds the texts that answer the question.

## Note (ADR 0040)

Since Module 12, Lesson 4, the store stage replaces the chunks of an article in one transaction, and a chunk whose text did not change makes no request. The three consequences about old positions, about a job that stops between two rows, and about paying again are corrected.

## Note (ADR 0047)

Since Module 14, Lesson 3, `HelpArticleChunk::readableIn()` also reads the current audience of the article. This record rejected a join with the article in place of the audience of the chunk. The filter now has the two: the copy in the chunk is old from the import of a new audience to the end of the ingestion.
