# The chunks of a help article are replaced in one transaction, and only text with a new hash goes to the embedding provider

The ingestion of ADR 0037 wrote each chunk by its article and its position. An admin removed the section about the platform fee from the tariff article. The article then had 6 chunks and the table had 7. The assistant stated the removed fee in three answers of three, with the article as its source, and `support:articles:status` said that each article was current. A job that stopped between two writes left chunks of two texts. And each ingestion sent each chunk again: 11,903 tokens for a run with no change.

The chunks of a help article are replaced in one transaction, and only text with a new hash goes to the embedding provider.

- **Three parts.** `IngestHelpArticle` plans (load, clean, chunk, hash) and embeds with no write. Then one transaction locks the article, compares its content hash with the hash that the plan read, deletes the old chunks, and inserts the new ones. A search reads the complete old set or the complete new set.
- **The request is before the transaction.** No lock waits for the provider. An article that changed during the request gets nothing: the ingestion of the new text writes its chunks.
- **The hash of the embedded text.** `text_hash` is the hash of the context header and the content. A new chunk with the hash of a stored chunk of its article, from the current model, takes the vector of that row.
- **The cache of documents.** `EmbedTexts` reads the vector of a document from the cache of the SDK, for 30 days (`ai.caching.embeddings.document_seconds`). It serves a text with no row: a try after a failed write, an earlier text that comes back, and a measurement of a chunk size.
- **Old text until the new set is ready.** `HelpArticleChunk::searchable()` needs only a vector of the current model. `support:articles:status` names each article that waits, with its age. Above `support.articles.chunks.max_stale_minutes` (30), it fails and writes a warning. The scheduler runs it each ten minutes.

| Measure | Before | After |
|---|---|---|
| Chunks of the removed section in the index | 1 | 0 |
| A run with no change (`--all`) | 36 requests, 11,903 tokens | 0 requests, 0 tokens |
| One corrected sentence in an article of 6 chunks | 6 texts | 1 text, 120 tokens |
| The second try after a failed write | 1,155 tokens | 0 tokens |

## Considered Options

- **A write by position, and a delete of the last positions.** Rejected: it corrects the shorter article, and a job that stops still leaves chunks of two texts.
- **A delete before the request.** Rejected: the article is out of the search for the time of the request, and for the time of an outage.
- **The request inside the transaction.** Rejected: a request takes seconds and can take 30. The import would wait for the lock on the article.
- **No article in the search while it changes** (the rule of ADR 0032). Rejected for chunks: the assistant then gets only near chunks of other articles, and Module 11 measured that it answers from them. The price is an old answer until the ingestion ends, and the status command limits that time.
- **Only the cache of the SDK.** Rejected: a cleared cache makes each ingestion pay again. The rows are durable.
- **Only the hash in the rows.** Rejected: a vector that no transaction stored is lost, and the next try pays again.
- **A column on the article for the hash of its last ingestion.** Rejected: each chunk already has `article_hash`, and one transaction writes all chunks of an article. A second record can disagree with the first.
- **A second complete index and a switch.** Not used now. A new embedding model needs it: see the consequences.

## Consequences

- A search never reads a mix of two texts of one article. PostgreSQL does not make a reader wait for the transaction: a read during an open replace of 100 rows took 2 milliseconds.
- For the time of an ingestion, and for the time of an outage, the search answers from the old text. When a rule must go at once, delete the article: the foreign key removes its chunks in the transaction of the import.
- After a change of a chunker setting, the old chunks answer until each article has its new ones. During the run, the index holds articles of two settings, and each article has one.
- After a change of the embedding model, no old vector can be used, and the search is not complete until the ingestion ends. Module 37 works on this.
- The id of a chunk changes at each ingestion. Do not store it in a different table: use the article.
- The rows from before this record have no text hash. The first `support:articles:ingest` after the migration embeds each article one more time.
- The cache holds vectors under a hash, and no text. A vector can give back a part of its text, so protect the cache as you protect the table.

## Note (ADR 0047)

Since Module 14, Lesson 3, a new audience of an article hides its old chunks at the import from each app that cannot read the new audience. A change of the text only still answers from the old chunks until the ingestion ends.
