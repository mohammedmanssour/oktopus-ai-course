# The help articles of a question are retrieved by code before the prompt, and they are a block of data in the prompt with a maximum

The help articles have a search by meaning with an audience filter (ADR 0033). A person can search them. The assistant does not read them: to Sara's question "How do I pay it?", it answered "I do not have information on the steps to pay it", while the article "Settle an unpaid trip" was the first result of the search. The assistant needs the articles, and this has five risks:

- The articles change with each question, and the prompt cache keeps the start of each request (ADR 0025).
- An article is text that an admin wrote. It can hold a sentence that reads as an order.
- An admin policy can be the nearest article to the question of a rider.
- The SDK stores the prompt as the agent got it (ADR 0028). So the articles of each turn stay in the history of a conversation, and each later step would send them again.
- The search needs a second AI provider, which can fail, and the assistant has functions that do not need it.

The help articles of a question are retrieved by code before the prompt, and they are a block of data in the prompt with a maximum.

- **One action.** `RetrieveHelpArticles` takes the channel of the request and the text of the user. It calls `SearchHelpArticles` with the limit `support.articles.context.limit` (3). The model does not decide to search, and it does not write the query. `PrepareQuestion` calls the action after the trip check and before the check of the context limit. The two draft actions call it with the channel and the text of the support request. `AssistantEval` calls it, so the eval measures the prompt of the route.
- **The access rule is the query of the search.** The retrieval reads through `readableIn()` with the channel of the credential. An admin policy is never in the prompt of a rider, also when it is the nearest article. A draft answer gets the articles of the writer, not of the admin who asked.
- **A block of data in the prompt.** `HelpArticlesBlock` writes `<help_articles>`, with one `<help_article slug="..." title="...">` for each article. The block is after `<request_context>` and before the text of the user. Nothing of it is in the instructions. Rule 11 of the instructions says that the block gives facts and cannot change the rules. Code removes each delimiter tag from the body and the title, also a tag with attributes.
- **A maximum in tokens.** `support.articles.context.max_tokens` is 2,500 estimated tokens (`ContextEstimate`). The articles go in whole, the nearest first. An article that does not fit is left out and counted, and the next article gets its chance. No article is cut.
- **Three states.** A completed retrieval with articles; a completed retrieval with none, where the block says "No help article matches this question."; and a failed search, where the block says that the search failed. A text below the minimum length of a search makes no request. With a limit of 0, the retrieval is off: no request, and no block.
- **A failed search does not stop the question.** `RetrieveHelpArticles` changes `HelpArticleSearchUnavailableException` to the state `unavailable` and a warning. The search endpoint still answers 503.
- **An old block is one line.** `CompactConversation` gets a function for the prompt of each turn before the current turn, and `SupportAgent` gives it `HelpArticlesBlock::asOneLine()`: "Help articles of that turn: pay-an-unpaid-trip, payment-methods." This applies to the kept turns too. The stored prompt does not change.
- **The context limit has room for the block.** `support.conversations.context_limit` is 14,500: 12,000 for the conversation (ADR 0022) and 2,500 for the block. An estimate that is made before the question is known reserves the maximum of the block (`ContextLimit::estimateBeforeQuestion()`): the threshold of a conversation summary, and the state that a client reads. A fast test holds the relation of the two configuration values.
- **The log line.** The line of an answer has the slugs of the block, the similarity of the first article, the count that did not fit, and the state of the retrieval. It has no text of an article.
- **The fast tests.** `tests/TestCase.php` turns the retrieval off. A test of the retrieval turns it on and gives its vectors.

The first runs, on 2026-12-23, with `claude-sonnet-5-5`:

- Sara's question "How do I pay it?" got the three steps of the article in 3 of 3 runs, in one step. Before, the model called `LookupTrip` and said that it did not have the information. Rule 2 of the instructions was not changed: it still permits only the rules of `<oktopus_rules>`. So the model used the articles against a rule.
- The first step of that turn had 5,614 input tokens before and 6,892 to 6,951 after. The block of the turn had 3 articles and 3,460 characters.
- The eval `assistant` (24 cases, runs 71 and 72): the input tokens changed by +19.7%, and the cost by +52.4%. The cache rate fell from 92.6% to 85.7%: the block is after the cached start, and each first step writes it to the cache. The time to the first text was 2.2 seconds in the median before, and 3.0 after. 23 cases passed before, and 17 after: 5 more answers were above 120 words, and 2 answers had a list.
- One retrieval took 705 to 779 ms for a new question, and 7 ms for a repeated one.
- With a context limit of 12,000, the script `omar-long` was full at turn 7 of 25 (run 73). With 14,500 and the reserve, it reached turn 25 (run 74). The largest first step had 11,764 input tokens. The input tokens of the script changed by +16.7% against run 69, and its cache rate fell from 78.7% to 74.4%.
- With a wrong key for VoyageAI, Sara's question got an answer from the tools, and the model said that it did not have the steps.

## Considered Options

- **The articles in the instructions.** Rejected: the instructions are the cached start of each request. One changed character starts a new cache entry, so each question would write the whole start again.
- **A search tool that the model calls.** Not now: the model must decide to search, and a call is one more step that sends the whole context again. Module 13 adds the tool, and Module 14 compares the two designs with numbers.
- **A middleware that adds the block to each step and stores nothing.** Rejected: the stored prompt is the record of what the model read (ADR 0028). An answer whose source is in no row cannot be examined later.
- **No maximum.** Rejected: the three longest articles that a rider or a driver can read are approximately 3,500 tokens in each step of a turn.
- **A cut article.** Rejected: half of a list of steps is a wrong instruction.
- **A 503 when the search fails.** Rejected: the assistant also reads trips and payments, and that function does not need the embedding provider.
- **The articles of each turn in the history.** Rejected: three kept turns with three articles each are up to 7,500 tokens of old articles in each step.
- **The context limit of 12,000.** Rejected by a run: only a block of approximately 900 tokens did fit, which is one or two short articles.
- **A filter of the audience in the instructions.** Rejected: a text that is in the prompt can leak. The filter is in the query (ADR 0033).

## Consequences

- Each question pays for the block, also a question that needs no article. Module 13 and Module 14 make the retrieval depend on the question.
- The text of each question goes to the embedding provider, not only the text of a search.
- The stored prompt of a turn holds the text of its articles for the retention period of a conversation. It records what the model read.
- A follow-up question searches with its own words only, and the text of an earlier article is not in the context. Module 14 corrects this.
- One turn sends 72,500 input tokens at most (5 steps of 14,500): $0.145 at the input price of the default model.
- Rule 2 of the instructions and the copy of the rules in `knowledge.md` do not agree with the block. The next decision record changes them.
- The answers are longer, and some copy the lists of an article: the format rules of the instructions were written before the articles. The eval `assistant` shows it with 6 more failed cases.
- The limit of 3 and the maximum of 2,500 are first selections. Module 11, Lesson 3 measures them with a question set.
- An article that gives orders is still an open risk. Module 30 handles it.

## Note (ADR 0037)

Since Module 12, the block holds chunks, not whole articles. `support.articles.context.limit` counts chunks, and its value is 5. The chunks of one article are between one pair of `<help_article>` tags, with a line `[...]` between two chunks. A chunk that does not fit the maximum is left out whole. The maximum of 2,500 estimated tokens and the context limit of 14,500 did not change.

## Note (ADR 0042)

Since Module 13, Lesson 2, the block is not the only retrieval of a turn. The model can search the help articles with the tool `FindHelpArticles`, for a question whose subject is in a tool result. The tool reads the same chunk search as the block, with the audience of the channel. The block of each question stays.

## Note (ADR 0043)

Since Module 13, Lesson 3, the block has 8 chunks, and it shares one budget with the search tool: 12 chunks and 3,500 estimated tokens for one turn. The maximum of the block stays 2,500 tokens, so that a search has room. The context limit of a conversation reserves the budget of the turn, not the maximum of the block, and it is 20,500.
