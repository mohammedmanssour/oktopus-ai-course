# A chunk is readable only when its own audience and the audience of its article permit it

Since ADR 0037, each chunk has a copy of the audience of its article, and the search filters by this copy only. The import changes the article, and the ingestion changes the chunks later, on the queue (ADR 0040). Between the two, the copy is old.

An admin changed `ask-for-a-refund` from `rider` to `admin`, and the worker of the AI queue did not run. Measured on 2026-12-25:

- **The assistant gave the text to a rider.** "How do I ask for a refund?" had the two chunks of the article as its nearest chunks. The answer gave its steps. The check of the sources (ADR 0035) hid the name of the article, and not its text.
- **Each way to read chunks had the error:** the block of the prompt, the search tool, the search page, and the search by code of the trip tool. They share one query.
- **7 of the 113 cases of the question set** had a chunk of the article in their block, 10 chunks in total (run 166).
- **The time has no fixed end.** It is the time of a job, or of an outage. After the last try of the job, it ends when a person runs the ingestion.

A chunk is readable only when its own audience and the audience of its article permit it.

- **Two conditions in one query.** `HelpArticleChunk::readableIn()` checks the audience of the chunk, and with `whereHas()` it calls `HelpArticle::readableIn()`. One SQL statement reads the two tables at one moment.
- **The two audiences are two facts.** The audience of the chunk says who could read the text when the ingestion made it. The audience of the article says who can read the article now.
- **A change hides, and it never shows too early.** From `rider` to `admin`, the old chunks are hidden from riders at the import. From `admin` to `rider`, riders get the new text after the ingestion, and never the old one.
- **The eval has the field `readable`.** Each chunk of a block must be readable for the app of its case. PHP checks it, apart from the query, so it also finds an error of the query.
- **`support:articles:status` names each article whose chunks have an old audience**, with the two audiences.

The result, with the same change of the article: 0 of 113 cases with a leak (run 168). With no change of an article, each score of the eval `retrieval` is the same as before (runs 164 and 169). The median time of the query is 0.6 to 0.7 ms with two conditions, and 0.5 ms with one (200 queries of each, 93 chunks).

## Considered Options

- **The import copies the new audience to the chunks.** Rejected: it corrects one direction and opens the other. When `refund-policy` became a short article for riders, 7 chunks with the old text for admins became readable.
- **The import copies the audience only when fewer readers can read the article.** Not selected: it gives the same result, but the import must then compare audiences. `rider` and `driver` have no order, so that comparison is one more rule that can be wrong.
- **The import deletes the chunks of an article with a new audience.** Rejected: admins then lose the article for the time of the ingestion, and the kept vectors of ADR 0040 are lost.
- **Only the audience of the article.** Rejected: an admin policy that becomes a rider article shows its old text until the ingestion ends.
- **A filter in PHP after the search.** Rejected: hidden chunks take the places of the limit, and each caller must remember the filter.
- **A rule in the prompt.** Rejected: the hidden text is in the context before the model can obey the rule. With a label on the article and a rule, the model obeyed in 3 of 3 runs. That is a behavior of a model, and not a guarantee. Code that can write the label can also remove the text.

## Consequences

- The query reads two tables. ADR 0037 rejected a join, because a query that forgets it returns each chunk. The scope holds the two conditions, and `ChunksAreReadThroughTheAudienceTest` requires the scope.
- After a change of the audience, some readers do not find the article until its ingestion ends. When the worker stops, the search has less text, and never too much.
- An article that keeps its audience and loses a paragraph still answers from the old text until its ingestion (ADR 0040). When a text must go at once, delete the article.
- An answer from before the change stays in the conversation of the rider. The filter controls new reads only.
- When the table grows and PostgreSQL uses the HNSW index, read the plan of the query again. An approximate index with a filter can return fewer rows than the limit.
