# The assistant can search the help articles with a tool that reads the one chunk search, with the audience of its channel, and the block of each question stays

Since ADR 0034, code searches the help articles before each prompt, with the words of the user, and puts the nearest chunks in a block. Since ADR 0041, an answer states a rule only from a chunk of its turn. One type of question stayed without its rule:

- **The subject is in the data, not in the words.** Malik asks "What happened to my last trip? Do I pay for it?". His words name no subject. The search with these words finds `pay-an-unpaid-trip` and `a-refused-payment`. The model then reads trip 280 with a tool: the driver cancelled it. The article `when-the-driver-cancels` gives the rule of the cost, and the turn does not have it.
- **The answer had the facts and no rule.** In 3 of 3 runs, the answer gave the state of the trip and of the payment, and no source. One answer ended with "I do not have more information than its status." The article says that Oktopus gives the reserved amount back, and what the rider does next.
- **The search runs one time, too early.** The model knows the subject after its tool call. It had no way to search with it.

The assistant can search the help articles with a tool that reads the one chunk search, with the audience of its channel, and the block of each question stays.

- **The tool.** `FindHelpArticles` is in the tool set of each user, for an answer and for a draft. The model writes one argument, `query`: one full question in English, with the subject that a tool result gave, and with no id, no name, no date, and no amount.
- **The block stays.** Code still searches before each prompt. Most questions name their subject, and the block answers them in one step. The tool is the second search, for the question that the block cannot answer.
- **It is the `SimilaritySearch` of the SDK, with a closure of Oktopus.** The form of the documentation, `SimilaritySearch::usingModel(HelpArticleChunk::class, 'embedding')`, was run on 2026-12-25 with the query "My driver cancelled the trip. Do I pay?": 6 rows and 6,976 characters of JSON, with two chunks for drivers and one chunk of the admin policy `refund-policy`, each column of each row, and no slug. Its minimum similarity is 0.6: a second query got "No relevant results found.". It gives the text of the query to the query builder, which makes its own embedding request. So the tool gives `SimilaritySearch` a closure that calls `RetrieveHelpArticles`, and an architecture test forbids `usingModel()`.
- **One vector search.** `SearchHelpArticleChunks` serves the search page, the block, and the tool: one audience filter, one minimum similarity (0.35), one embedding action (`EmbedTexts`, with the input type of a query, the limits, and the cache).
- **The audience comes from the channel.** A tool is a permission (ADR 0020). This tool reads no data of a user, so it starts at the channel of the run, not at a user (ADR 0014). The channel is a constructor value. It is not an argument, so the model cannot select the audience. The admin panel has no tool set, and no tool is built for it.
- **The result has the form of the block.** `<help_articles>` with one `<help_article>` for each article. So rule 2, the source line, the cleaning of the delimiters, and the one line of an earlier turn are the same for the two ways.
- **Four chunks and 6,300 characters at most** (`support.articles.tool.limit`, `MaxResultCharacters`). The block has the same limit.
- **Two searches for one message** (`support.articles.tool.max_searches`). A run has 5 steps. After two searches, the tool makes no request, and its result tells the model to answer from what it has.
- **A failed search is a result.** When the embedding provider is down, the result says that the search failed. The run continues, and the model says that it cannot read the help articles now. This answer is not a refusal: `[NO_ANSWER]` counts the questions that no article answers.
- **The chunks of a turn.** `TurnChunks` is one object for each run. It holds the chunks of the block, and the tool adds the chunks of each search. `AnswerSources` reads the articles of the two (ADR 0041), so a source from a search is shown, with its section.
- **An earlier search is one line.** In each later turn, the result of a search is "Help articles of that search: slug.", also in a kept turn (`CompactConversation`, `$earlierResult`). The transcript reads the sources of a stored turn from its stored prompt and from its stored search results.
- **The instructions.** The part `tools-articles.md` says when to search, when not, and how to write the query. Rules 11 and 12 name the result of a search next to the block. The switch `support.articles.tool.enabled` removes the tool and the part together. Since ADR 0046, `support.articles.mode` replaces the switch, and the part of this mode is `tools-articles-block-and-tool.md`.
- **The log.** The line "The model answered a question." has `help_article_searches` and `help_articles_found`. It has no text of a query.
- **The eval.** The eval `answers` has the field `searches`, a maximum, and two groups of questions of a rider whose subject is in a trip: `data` (five cases) and `unseen` (three cases). No example of the instructions is the question or the query of a case of these groups: a case that an example answers measures the example, and not the model.

The runs, on 2026-12-25, with `claude-sonnet-5-5`:

| Measure | Before (runs 32 to 34) | After (runs 77 to 82) |
|---|---|---|
| Cases of the group `data` with the expected source | 2 of 5, in each run | 4 of 5, in each run |
| The six cases whose block does not hold the article (three of `data`, three of `unseen`) | 0 of 9 for `data`. No run for `unseen` | 13 of 18 |
| Of these, the four cases whose block holds no near article | | 12 of 12 |
| Of these, the two cases whose block holds a near article (`fadi-did-not-cancel`, `walid-last-trip-money`) | | 1 of 6 |
| Searches for the two cases whose block holds the article | no tool | 0 of 6 |
| Input tokens of Malik's question | 22,883 in 3 steps | 35,331 in 4 steps |
| Cost of Malik's question | $0.0060 to $0.0066 | $0.0108 to $0.0110 |
| Time of Malik's question | 5.4 to 5.6 s | 6.1 to 7.4 s |
| Input tokens of the first step of a question | 7,384 | 8,285 |

- The eval `answers` with each case (run 83): 30 of 39 passed. `source` passed 19 of 21, and `refuses` 38 of 39, as before (`omar-platform-fee`). Five of the 39 cases searched: four of the six cases that need a search, and one case of the group `none` (`hassan-driver-payout`), which searched one time and then gave its refusal.
- The eval `assistant` (run 84): 18 of 24 passed, as in run 28. `tools` passed 19 of 19, and no case searched. Five failures are `max_words`, and one is `plain_text`.
- The known loss is a block with a near article. The block of `fadi-did-not-cancel` and the block of `walid-last-trip-money` hold `the-reserved-amount-on-your-card`. The model searched in 1 of their 6 runs. In the other runs it answered from the block, with that source or with no source. The instructions tell the model to search when the block does not give the rule, and the model decides that a near article gives it.
- Two questions in Arabic whose passage the block does not hold (`walid-app-cancelled-ar`, `majid-application-wait-ar`) were asked one time each. The model searched for neither: the subject of each is in the words of the user.

## Considered Options

- **`SimilaritySearch::usingModel()` with a query closure.** Rejected: the closure can add the audience, but the tool still embeds the query in the query builder, with its own minimum, and returns each column as JSON. Oktopus would have two vector searches of one table, with two access rules to keep the same.
- **The tool in place of the block.** Rejected for now: each question would need two steps or more, and the model decides whether it reads an article. In run 83, 33 of 39 cases needed no search. Module 14 compares the two ways with numbers.
- **No tool, and a second search by code after each tool result.** Rejected: code does not know which words of a tool result are the subject. The model does.
- **The audience as an argument of the tool.** Rejected: the model writes the arguments, and a text in a tool result can ask it to write "admin".
- **The result as JSON.** Rejected: the model already reads one form of the articles, and the rules, the source check, and the compaction are written for it.
- **No limit of searches.** Rejected: the step limit of the agent would be the only guard, and a run that reaches it has no answer.
- **The tool starts at the user, as each other tool does.** Rejected: it reads no row of a user. A parameter that the query does not use is a false statement about the access rule.

## Consequences

- A search adds one step. Malik's question has 52% more input tokens and takes approximately 1 to 2 seconds longer. The prompt cache holds most of the tokens.
- The definition of the tool and its instruction part add approximately 800 tokens to each request, also to a request that does not search. A new tool definition starts a new entry of the prompt cache for each channel.
- The context limit of a conversation (ADR 0022) reserves 2,500 tokens for the block and nothing for a search result. With the larger start of a request, a conversation reaches the threshold of the summary earlier. Module 13, Lesson 3 measures the turn and sets the limits again.
- The chunks of a turn now come from two places, and one chunk can be in the block and in a search result. Module 13, Lesson 3 gives the turn one budget.
- The model decides when to search. In 1 run of 3, one case with a near article in its block got no search. The eval counts this in each run.
- A question whose subject is in its words, in a language that is not English, gets no search. Module 14 handles the words of the question. ADR 0045 measured it: with the mode `written`, the article search has the correct article at rank 1 for the two questions above, and the block has the passage of each. The mode is off by default, so with the default the low ranks stay.
- The query goes to the embedding provider. The instructions forbid an id, a name, a date, and an amount in it, and code does not check this. The log has no text of a query.
- The architecture test `ToolsStartAtTheUserTest` now has a list of tools that start at the channel. A tool goes on it only when it reads no row of a user.
- A stored turn from before this record has no search result. Its sources come from its stored prompt only.

## Note (ADR 0053)

The tool is also the second search for a message with two parts. The block can have the answer of one part only. One line in the instructions of the tool now says so. Before the line, the model answered 7 of 18 such messages completely, and after it 22 of 24.
