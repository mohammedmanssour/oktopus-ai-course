# The search of help articles embeds the question in the action, filters the audience in the query, and has a measured minimum similarity

Each help article has a current vector (ADR 0032). A rider, a driver, and an admin now search the articles by the meaning of a question. The search has four risks:

- Laravel can embed a text inside the query builder. `whereVectorSimilarTo()`, `whereVectorDistanceLessThan()`, `orderByVectorDistance()`, and `selectVectorDistance()` call the macro `toEmbeddings()` of the SDK when they get a text. That is a paid request with the default provider, no input type, no limits of `EmbedTexts`, the default timeout of 30 seconds, and the exceptions of the SDK.
- A search always returns its limit of articles, also for "What is the weather today?". Laravel has a default minimum similarity of 0.6, which is a value of no embedding model.
- An admin policy can be the nearest article to the question of a rider.
- Each search is a request to a second AI provider, and the provider can fail.

The search of help articles embeds the question in the action, filters the audience in the query, and has a measured minimum similarity.

- **One action.** `SearchHelpArticles` normalizes the question (lower case, one space between words), gets its vector from `EmbedTexts` with the purpose `Query`, and runs one SQL query. The query builder gets the vector, never the text. `EmbeddingsComeFromEmbedTextsTest` holds the list of the classes that build a vector query, and each one has a test that counts its embedding requests.
- **The access filter is in the query.** The query reads through `readableIn()` with the channel of the credential, and through `searchable()`. The audience is not a parameter of the request. A test holds the case where the admin policy is the nearest article.
- **A measured minimum similarity.** `support.articles.search.min_similarity` is 0.30. Measured on 2026-12-22 with `voyage-4`, 1,024 dimensions, and the 36 articles: the first result of 18 probe questions. The questions that an article answers scored 0.396 to 0.654. The questions that are not about Oktopus scored 0.100 to 0.213. 0.30 is the middle of the space between the two groups.
- **The limit.** 5 articles by default, 10 at most. The query has the form `ORDER BY distance LIMIT n`, which the HNSW index supports.
- **"Nothing found" is a result.** No article at or above the minimum is a 200 with an empty list. The client shows the way to send a support request.
- **The response.** The slug, the title, the audience, an extract of 160 characters, and the similarity with three decimals. It has no vector.
- **One article.** `GET support/articles/{slug}` reads through the same scope. An article of a different audience and an unknown slug give the same 404.
- **The cache of a question.** `EmbedTexts` reads the vector of a query from the cache of the SDK, and writes it there, for 7 days (`ai.caching.embeddings.query_seconds`). The key is a hash of the model, the dimensions, the options, and the text. The value is the vector. A document is never cached.
- **A provider error.** An error or a timeout of the provider becomes `HelpArticleSearchUnavailableException`: a 503, with no text of the provider, after 5 seconds at most. The search has no second way to find an article.
- **The cost control.** A limit of 60 searches for each user in one hour, in the three apps together, and a question of 3 to 300 characters. The search uses no daily token budget.

The first runs, on 2026-12-22:

- The questions that no article answers but that are about Oktopus scored 0.186 to 0.458. With 0.30, 4 of 5 of them get a near article that does not answer them. No minimum similarity separates them from the questions that an article answers.
- "My card was charged two times." found "Settle an unpaid trip" first (0.411), and the correct article second (0.400).
- One search took 0.730 seconds, and the request to VoyageAI took 712 ms of it. The same question again took 0.021 seconds. The SQL query took 0.316 ms.
- A question costs 4 to 13 tokens of `voyage-4`: less than $0.000001.

## Considered Options

- **A text in `whereVectorSimilarTo()`.** Rejected: it hides a paid request in a query, with no input type and a timeout of 30 seconds. Its vector differs from the vector of `EmbedTexts`: "how do i pay it?" scored 0.410 against 0.396 for the first article.
- **The default of 0.6.** Rejected: with `voyage-4`, it removes the correct article of 5 of 8 questions that an article answers, also Sara's question "How do I pay it?" (0.396).
- **No minimum.** Rejected: each search returns its limit of articles, also "Write me a poem." (the first scored 0.100).
- **A filter in PHP after the query.** Rejected: the query reads rows that the user must not read, a page can be empty when rows exist, and a count can show that an admin policy exists.
- **An error for an empty result.** Rejected: no near article is a normal state of a search, and the client has a next step for it.
- **No cache for the question.** Rejected: users ask the same questions, and each one would wait 0.7 seconds for a request.
- **A charge on the daily token budget.** Rejected: a search costs less than $0.000001. A rate limit bounds it.
- **One route for all apps with an audience parameter.** Rejected: the audience must come from the credential (ADR 0001), not from the client.

## Consequences

- The query builder makes no embedding request in the code of Oktopus.
- A result set never holds an article outside the audiences of the channel.
- The minimum similarity is a number of one model, one number of dimensions, and one set of articles. It must be measured again when one of them changes. Module 11 measures it with a question set and the hit rate.
- A provider failure is a 503 until Module 15 adds a keyword search.
- The cache holds the vector of each question for 7 days. A vector can give back a part of its text.
- Module 11 calls `SearchHelpArticles` for the assistant.

## Note (ADR 0037)

Since Module 12, the vector search reads chunks. `SearchHelpArticleChunks` has the SQL query of this record, with the same three conditions on the table `help_article_chunks`: the audience is a column of the chunk. `SearchHelpArticles` calls it and keeps the best chunk of each article, so the response of the search page has the same form. The minimum similarity is the similarity of a chunk, and it is 0.35 since the measurement of ADR 0037.

## Note (ADR 0040)

Since Module 12, Lesson 4, the vector of a document is cached too, for 30 days (`ai.caching.embeddings.document_seconds`). The input type is a part of the key, so a document and a query with the same text have different keys.

## Note (ADR 0050)

Since Module 15, a failure of the provider is not always a 503. A keyword search reads the chunks from a full-text index, and `similarity` is then null in the response. The 503 stays for a question whose words are in no chunk.
