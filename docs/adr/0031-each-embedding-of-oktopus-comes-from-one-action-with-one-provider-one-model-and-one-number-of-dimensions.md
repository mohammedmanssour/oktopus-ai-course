# Each embedding of Oktopus comes from one action, with one provider, one model, and one number of dimensions

Oktopus selected RAG for its help articles (ADR 0030). RAG needs a search that finds the article "Settle an unpaid trip" for the words "How do I pay it?". A keyword search does not find it. A search by meaning needs an embedding: a list of numbers that an embedding model makes from a text, so that texts with a similar meaning get numbers that point in a similar direction. The similarity of two embeddings is the cosine of the angle between them.

The SDK has no embeddings from Anthropic. Its default embedding provider in `config/ai.php` was `openai`, with no key. The SDK makes an embedding from many places: `Embeddings::for()`, the macro `Str::of()->toEmbeddings()`, and the query builder of Laravel when it gets a text in place of a vector. Each place takes its own provider, model, dimensions, and timeout, or a default of the package.

A vector of one model has no meaning next to a vector of a different model. A vector of 1,024 numbers cannot be compared with a vector of 512. So the model and the dimensions are a part of each stored vector.

Each embedding of Oktopus comes from one action, `EmbedTexts`, with one provider, one model, and one number of dimensions.

- **One provider: VoyageAI.** `ai.default_for_embeddings` is `voyageai`. The key is `VOYAGEAI_API_KEY`.
- **One model and one number of dimensions, fixed in the configuration.** `ai.providers.voyageai.models.embeddings` has `voyage-4` and 1,024. They are values of `config/ai.php`, not of `.env`: a change is a project, not a setting.
- **One action.** `Modules\Ai\Actions\EmbedTexts` takes a list of texts and a purpose, and returns one vector for each text, the model, the dimensions, the tokens, and the cost. It names the provider and the model in the call, with no list of providers. It refuses an empty list, an empty text, and a model with no price before the request. It refuses a response with the wrong count of vectors or of numbers.
- **A purpose for each text.** `EmbeddingPurpose` has `Document` (a help article) and `Query` (a question). Each sends the `input_type` of VoyageAI, and `truncation` false: VoyageAI then refuses a text above the maximum input of the model, in place of a vector of the start of the text. A query has a timeout of 5 seconds, and a batch of documents 30.
- **The errors of Module 1.** A connection error or a timeout becomes `AiProviderTimeoutException`, and each other error of the provider becomes `AiProviderUnavailableException`. The two exceptions moved from the Support module to the Ai module.
- **A price and a log line.** `Modules/Ai/config/prices.php` has the table `embedding_models`, with one price for an input token. `LogEmbeddingRequests` writes one line for each embedding request of the SDK, also a request that does not come from `EmbedTexts`: the provider, the model, the input type, the count of texts, the tokens, the cost, and the duration. The line has no text and no vector.
- **No real request in a test.** `TestCase` gives the embeddings a fake that refuses each request. A test gives its vectors with `FakeVectors`.

The first runs, on 2026-12-22: a vector of `voyage-4` has 1,024 numbers and a length of 1. The question "How do I pay it?" had 5 tokens, took 803 ms, and cost $0.0000003. Against six full articles, "Settle an unpaid trip" was first with 0.398, and the second was at 0.374. With the context "My last trip was not paid.", it was first with 0.679, and the second was at 0.544. Without the input type, the first and the second article were the same, two articles with near scores changed places, and a score changed by up to 0.045. A query took 702 to 803 ms, and the 20 articles of the user app took 1,568 ms in one request, for 5,421 tokens and $0.000325. A text of 59,850 words got status 400 from VoyageAI. Each run of the lesson together cost $0.0006 at the list price.

## Considered Options

- **The macro `toEmbeddings()` or `Embeddings::for()` at each call site.** Rejected: each call site selects its own model, dimensions, input type, and timeout, and nothing checks that they agree.
- **The default provider and model of the SDK.** Rejected: the default provider was `openai`, with no key, and a default of a package can change in an upgrade. Each stored vector is then wrong, with no error.
- **A failover list, for example VoyageAI and then OpenAI.** Rejected: a text failover gives a different answer, but an embedding failover gives numbers with no meaning next to the stored vectors.
- **The largest model, `voyage-4-large`.** Rejected for now: it costs $0.12 for one million tokens against $0.06, and no measurement of Oktopus shows a need. The models of the voyage-4 family make vectors that VoyageAI documents as compatible, so a later change does not need a new embedding of each article. Module 11 measures the search.
- **Fewer dimensions, for example 512.** Rejected for now: 36 articles need little storage. A change of the dimensions is a migration of the vector column.
- **An embedding model on the server of Oktopus.** Rejected for the course: it adds a service to run and to scale. It keeps the texts in the company, and a company that may not send texts to a second provider uses it.
- **No input type.** Rejected: VoyageAI documents it for retrieval, it costs nothing, and the scores with it and without it are different. One setting must be used for each stored vector and each query.
- **Two new exceptions for embeddings.** Rejected: an AI provider that is down has one meaning, and one class for it.

## Consequences

- A change of the model or of the dimensions is a planned new embedding of each stored vector. Lesson 3 of Module 10 stores the name of the model with each vector.
- The text of each article and of each search goes to VoyageAI, a second AI provider. A company adds it to the list of the processors of its data.
- Each request has a cost record in the log, at the list price. The first 200 million tokens of `voyage-4` are free for each VoyageAI account, so the bill can be lower than the log.
- A similarity is a rank for one model, one number of dimensions, and one input type. A minimum similarity must be measured again when one of them changes (Lesson 4 of Module 10).
- A test that makes an embedding without vectors from the test fails. The default fake of the SDK returns random vectors, so a test with it passes or fails by chance.
- `input_type` and `truncation` are options of VoyageAI. A change of the provider changes `EmbeddingPurpose` too.
- A text above the maximum input of the model gets status 400, which `EmbedTexts` reports as an unavailable provider. Lesson 3 of Module 10 refuses such a text before the request.
