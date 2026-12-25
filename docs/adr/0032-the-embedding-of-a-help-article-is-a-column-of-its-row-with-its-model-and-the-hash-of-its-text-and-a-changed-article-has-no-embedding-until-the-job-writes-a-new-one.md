# The embedding of a help article is a column of its row, with its model and the hash of its text, and a changed article has no embedding until the job writes a new one

A search by meaning compares the vector of a question with the vector of each help article (ADR 0031). The vector of an article must exist before the question arrives, and it must stay true for the text of the article. The help articles change: the import of ADR 0030 updates a row when its file changes. A vector is true for one text and one model only. A vector of an old text puts the article in the search with a wrong rank, and nothing shows it.

The official image `postgres:18-alpine` has no vector type. PostgreSQL gets it from the extension `pgvector`.

The embedding of a help article is a column of its row, with the model and the hash of the text that it came from, and a changed article has no embedding until the job writes a new one.

- **The image.** The service `pgsql` of Sail and of CI uses `pgvector/pgvector:1.0.0-pg18-trixie`: PostgreSQL 18.7 on Debian 13 with pgvector 1.0.0. The tag names the version of pgvector and of Debian, so a rebuild gets the same sort order of text.
- **The columns.** `help_articles` has `embedding` (`vector(1024)`, nullable), `embedding_model`, `embedded_hash` (the content hash of the article when its vector was made), and `embedded_at`. The number of dimensions is a part of the type, so the database refuses a vector of a different length. The migration writes 1024 as a number, and a test checks that it is the number of the configuration.
- **The index.** An HNSW index with `vector_cosine_ops`, the cosine distance of the search.
- **A current embedding.** An article has a current embedding when its vector is not null, its model is the model of the configuration, and its `embedded_hash` is its `content_hash`. `HelpArticle::hasCurrentEmbedding()` is the rule in PHP, and the scopes `searchable()` and `withoutCurrentEmbedding()` are the rule in SQL. The search of Module 10, Lesson 4 reads only `searchable()` articles.
- **A changed article loses its vector in the same update.** `ImportHelpArticles` writes null to the four columns when it updates a row. The article is out of the search until a new vector is written.
- **The vectors are made on the AI queue.** `support:articles:import` dispatches `EmbedHelpArticlesJob` when an article has no current embedding. The import makes no request to an AI provider. The job is unique, and it obeys the rules of a queued AI run (ADR 0017): three more tries after an error of the AI provider, after 30, 120, and 600 seconds.
- **One action writes the vectors.** `EmbedHelpArticles` sends the title and the body of each article without a current embedding, in batches of 20, with the purpose `Document`. It writes each vector only when the content hash of the row is still the hash that it read. The vectors of a batch are written before the next request, so a retry sends only the articles that have no vector yet.
- **A text above the maximum input is not sent.** The tokenizer of `voyage-4` is byte-level, so a text has at most one token for each byte. `EmbeddingLimits` counts the bytes after the Unicode normalization of the tokenizer, and adds 100 tokens for the instruction of the input type. `EmbedTexts` refuses a text above 32,000 tokens, and a request above 1,000 texts or 320,000 tokens, before the request. `EmbedHelpArticles` leaves such an article out of the batch and names it. The bound is safe, not exact: an English text has approximately one token for four bytes.
- **Two commands.** `support:articles:embed` runs the action now and prints the articles, the requests, the tokens, the cost, and the time. With `--all`, it embeds each article again: the path for a change of the model. `support:articles:status` counts the articles with a current vector and without one, and fails when one is without.
- **No embedding in a migration or a seeder.** `DatabaseSeeder` imports the articles and makes no paid request. The developer runs `support:articles:embed` one time. CI has no key, and the tests give their own vectors.

The first runs, on 2026-12-22 with `voyage-4`:

- `support:articles:embed` embedded the 36 articles in 2 requests: 11,378 tokens, $0.000683, 2.1 seconds. A second run made no request.
- The change of one sentence in one article: the import wrote null to its vector, and the job embedded it again in one request of 160 tokens, $0.0000096.
- The refund policy with 420 more lines (49,216 bytes) was not sent. The job logged it, the command failed, and the status named it.
- The real tokens are far below the bound: 11,378 tokens for 48,251 bytes. The refund policy has 1,096 tokens, and its bound is 4,767.
- The 36 rows use 328 kB, and the HNSW index uses 296 kB. With 36 rows, PostgreSQL reads the table (0.8 ms) and does not use the index.

## Considered Options

- **A separate vector database.** Rejected: it is a second service to run, to back up, and to keep in agreement with the rows. A filter on the audience would need a copy of the audience in it. One PostgreSQL holds the vector next to the title and the audience, in the same transaction and the same backup. A separate store is a selection for millions of vectors or many queries each second, not for a knowledge base of a service.
- **A separate table for the vectors.** Rejected for now: one article has one vector. Module 12 divides a long article into chunks, and the vectors move to the chunks then.
- **A vector with no model name.** Rejected: after a change of the model, nobody can find the rows with an old vector.
- **An old vector that stays until the new one arrives.** Rejected: the article stays in the search with the rank of its old text, and nothing shows it. Module 12 makes the change of the chunks of an article atomic.
- **The embedding inside the import.** Rejected: a provider that is down would stop an import, and the import would wait for a paid request.
- **The embedding in the seeder.** Rejected: each `migrate:fresh --seed` would cost money, and CI has no key.
- **A text cut to the maximum input.** Rejected: the vector of the start of a text puts the article in the search for its first part only.
- **An IVFFlat index.** Rejected: it needs data in the table before it is built, and it must be built again when the data changes much. HNSW has no build step for new rows.
- **No index.** Rejected: with 36 rows the index is not used and costs nothing useful, but it is ready when the table grows. The migration of a large table to add an index later takes time.

## Consequences

- One database to back up. Sail, CI, and each server need an image or a plan with `pgvector`, and the right to create the extension.
- A volume of `postgres:18-alpine` is not reused with the new image. The two images sort text with different C libraries, and a text index of the old volume is damaged with no error at the start. A development database is recreated from a dump.
- A change of the dimensions is a new migration. A change of the model is `support:articles:embed --all`, then a measurement of the search.
- A changed article is absent from the search for the time of one job: seconds, or up to 750 seconds of delays during an outage of the provider.
- An article that is too long is absent from the search until its text is divided. The command and the job name it.
- The index costs nothing useful at this size and is ready for growth.
- Module 12 moves the vectors to the chunks of an article.

## Note (ADR 0037)

Since Module 12, a help article has no vector. The four columns of this record are gone from `help_articles`, and `EmbedHelpArticles`, `EmbedHelpArticlesJob`, and `support:articles:embed` are deleted. The vectors are in `help_article_chunks`: `IngestHelpArticle` divides each article into chunks and writes one vector for each chunk, with the model and the content hash of the article. The import does not change the chunks of a changed article: the chunks of the old text stay until the ingestion writes the new ones, and `support:articles:status` names the article. An article above the maximum input of the model is no longer out of the search, because each chunk is below it.

## Note (ADR 0040)

Since Module 12, Lesson 4, a changed article stays in the search with its old chunks until one transaction replaces them. The rejected option "an old vector that stays until the new one arrives" is now the rule, with the part that was absent then: `support:articles:status` names the article with its age, and fails above a maximum.
