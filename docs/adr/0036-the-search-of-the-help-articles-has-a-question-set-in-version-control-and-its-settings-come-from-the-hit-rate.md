# The search of the help articles has a question set in version control, and its settings come from the hit rate

Since ADR 0034, each question gets the best help articles for its reader in the prompt, and since ADR 0035 the answer names its source. Two problems stayed:

- Nobody knew how good the retrieval was. The minimum similarity came from 18 probe questions that one person selected (ADR 0033). The limit of 3 articles and the maximum of 2,500 tokens were first selections, not measurements.
- A wrong answer from the articles has two possible causes: the search gave the wrong articles, or the model used the correct articles badly. The eval `answers` gives one score to the two, and it calls a text model for each case.

The search of the help articles has a question set in version control, and its settings come from the hit rate.

- **A question set.** `Modules/Support/resources/evals/questions.json` holds questions in the words of a user, each in one app, with the articles that answer it (`expected.articles`) and a note with the reason of the label. A question that two articles answer accepts the two. The label is written before the search runs. Version 1 has 66 questions in the group `answered`: 21 texts of the demo support requests, the 8 probe questions of ADR 0033 that an article answers, and 37 written questions. Each of the 36 articles is the accepted article of a question. 10 questions are in Arabic, or in Arabic and English. 4 questions of the user app have an admin policy as their nearest article. 6 questions are from the admin panel: no prompt retrieves there yet, and the search page of an admin does.
- **The eval `retrieval`.** It runs `RetrieveHelpArticles` for each question, with no text model. `hit_at_1`: the first article of the block is accepted. `hit_at_k`: the block has an accepted article, where k is `support.articles.context.limit`. The maximum tokens of the block are a part of the measurement, so a hit at k is a hit of the prompt. The run stores the block, its estimated tokens, the articles that did not fit, and the rank of the first accepted article in a search of 10 with no minimum.
- **The version of a run is the version of the settings.** The column `instructions_version` holds a hash of the embedding model, the dimensions, the minimum similarity, the limit, the maximum tokens, and the hash of each article that the search can find. A score compares only with a score of the same version.
- **The eval contract is general.** An eval names the kind of its model (`ModelKind`): a text model with four prices, or an embedding model with one (ADR 0031). `ai:eval` reads the price in the table of that kind. The interface and the column keep their names.
- **Groups.** A case can have a group. `ai:eval --group` runs one group, and `ai:eval` and `ai:eval:show` give the score of each group. Each case result stores its group.
- **One question, one text.** A case of the eval `answers` names its question by `question_id`. It takes the text, the app, and the accepted articles from the question set. So the two evals measure the same question with the same label.
- **A table of the settings.** `support:articles:measure` runs the question set with each combination of the minimum similarity, the limit, and the maximum tokens, and prints the hit rate at 1 and at k, the mean estimated tokens of the block, and the articles that did not fit. It stores nothing.
- **Tests hold the rules of the set.** `QuestionSetTest` fails when an accepted article is not a file, when the app of the case cannot read it, when an article has no question, when a case has no note, or when a question of the source `demo` is not the text of a demo support request.

The runs, on 2026-12-23, with `voyage-4` and 1,024 dimensions:

- Run 80, with the settings of ADR 0034: `hit_at_1` 54 of 66 (81.8%), `hit_at_k` 63 of 66 (95.5%), 746 tokens, cost below $0.0001.
- The misses at k: "How can I talk to a real person?" (the correct article is first, at 0.259, below the minimum), "Can I pay the driver in cash?" (rank 4), and a question in Arabic about the wait for a driver application (rank 4, `apply-to-drive`, 707 words).
- The misses at 1: `a-different-route` is first for 5 questions: 4 about a fare, and 1 about a slow trip. Each of the 12 misses at 1 has an accepted article at rank 2 or 3, except the 3 misses at k.
- The table of `support:articles:measure` at the limit 3: 83.3% / 97.0% at 0.20, 81.8% / 95.5% at 0.30, 77.3% / 89.4% at 0.40. At the minimum 0.30: 81.8% at k with the limit 1, 95.5% with 3, 97.0% with 4 and 5. The mean block has 489, 1,509, 1,783, and 1,962 estimated tokens. With the limit 4, a maximum of 3,500 gains one question: the long article.
- Run 81 (minimum 0.20) against run 80: one question changes, "How can I talk to a real person?". No question that passed fails.

The selection: the minimum stays 0.30, the limit stays 3, and the maximum stays 2,500. With 66 questions, one question is 1.5 points, and a change of one question is not a result. 0.40 and the limit 1 lose 4 and 9 questions: these are results. 0.20 gains one question, and the questions that are not about Oktopus reach 0.213 (ADR 0033): the set has none of them yet. The comment of each value has its measurement.

## Considered Options

- **No set, and a look at some results.** Rejected: each change is then an opinion, and a change that breaks one question is not seen.
- **Questions that a model writes from the articles.** Rejected: a model copies the words of the article, and a question in the words of the article finds it. The score is high, and it measures nothing.
- **One score for the answer only.** Rejected: it cannot tell a miss of the search from a failure of the model, and each case costs a request to a text model.
- **The set in the database.** Rejected: a change of a label needs a review, as a change of code does. A file in version control has a history and a version.
- **An external tool for evals of retrieval.** Rejected: Oktopus has its eval command, its stored runs, and its price table. A second tool has a second format of results.
- **Nine runs of `ai:eval` with a change of `.env` between them, in place of `support:articles:measure`.** Rejected: nine stored runs that nobody compares one by one, and no line for the size of the block.

## Consequences

- A change of the search, of the embedding model, or of an article has a number. Run `ai:eval retrieval` after each change of an article: a new article can take the first place from a correct one. A repeated run reads each question from the cache, so it costs nothing.
- The set must grow with the articles. `QuestionSetTest` fails for an article with no question.
- One person wrote the set, and the same person wrote the articles. The labels need a review by a second person. Module 24 adds real cases and a hidden set.
- The set has only questions that an article answers. It cannot select the minimum similarity: a lower minimum can only gain hits on this group. Module 11, Lesson 4 adds the questions with no article and the questions that are not about Oktopus.
- Modules 12 to 16 measure each technique of retrieval with this set: chunks, the search as a tool, follow-up questions, hybrid search, and questions with two parts.
- The hit rate does not prove that an answer is correct. The eval `answers` measures what the model does with the block.
- A run of the eval `retrieval` prints "instructions" for the version of its settings.

## Note (Module 11, Lesson 4)

The set now has 94 questions in four groups: `answered` (66), `long` (14), `none` (9), and `off` (5). The minimum similarity was measured again with each group. An empty block for each question of the group `none` needs a minimum of 0.50. With 0.50, the hit rate at k of the group `answered` is 72.7%, and the hit rate at k of the group `long` is 28.6%. No minimum separates the groups, so the minimum stays 0.30. Module 13 gives the decision "this article answers the question" to the model, and it measures the decision with the group `none`.

## Note (ADR 0037)

Since Module 12, the fields `hit_at_1` and `hit_at_k` read the articles of the chunks of the block: a chunk of an accepted article is a hit. The version of a run also holds the name and the settings of the chunker. `support:articles:measure` has the column "Chunks", and its limit counts chunks. The scores of runs 80 to 91 are scores of whole articles.

## Note (ADR 0049)

Since Module 15, the set has the group `exact`, with 14 questions (127 in total). Each case with a passage also stores the rank of its passage. The recall and the mean reciprocal rank come from it. The hit rate stays the score of the block.
