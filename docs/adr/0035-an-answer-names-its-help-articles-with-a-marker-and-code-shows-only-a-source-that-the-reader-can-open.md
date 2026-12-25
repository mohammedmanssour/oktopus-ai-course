# An answer names its help articles with a marker, and code shows only a source that the reader can open

Since ADR 0034, each question arrives at the model with the best help articles for its reader. Three problems stayed:

- Rule 2 of the instructions permitted only the rules of `<oktopus_rules>`. The articles held the same rules, and more. The model had two orders that did not agree. It followed the articles in 3 of 3 runs, against the rule.
- `knowledge.md` held a copy of the rules, and the copy was wrong in one place: it said that the estimate is reserved "when a rider requests a trip". The code reserves it when a driver accepts the trip, and the article says so.
- Nothing told the user where an answer came from. A correct answer and an invented one looked the same, and an admin could not check a wrong answer.

An answer names its help articles with a marker, and code shows only a source that the reader can open.

- **The instructions keep the terms, and the articles keep the rules.** `knowledge.md` is now the block `<oktopus_terms>`: the currency, the estimate, the final fare, the tariff, the unpaid trip, and the refund. Each answer uses these words, and they never change. The authorization, the cancellation, and the driver application are not in the instructions. A help article holds each one. The wrong sentence about the reserved amount went with them.
- **Rule 2 names the articles.** "State a rule of Oktopus only if a help article in the block `<help_articles>` of the newest message gives it, or the block `<oktopus_terms>` gives it." The second half of the rule did not change: with no article, the model says that it does not have this information.
- **A marker on the last line.** Rule 12: the model ends the answer with one line `[SOURCE: slug]` for each article that it used, at most two, with the slug of the block of the newest message. The answer is plain text in a stream, so structured output is not available. The slug is the same in each language. An example of each task shows the line.
- **Code checks each source.** `AnswerSources` removes each marker from the text, also one in the middle of the text and one that the output limit cut. It looks for each slug among the help articles that the channel of the reader can open (`readableIn()`). A slug that is there is a source, with its title from the table. A slug that is not there is never shown, and `LogAnswer` writes the warning "An answer named a help article that its reader cannot open.".
- **The reader gets the sources, and never a marker.** The questions route returns `sources` with the slug and the title, and the app opens `support/articles/{slug}`. The `finish` part of the stream has the same list. The transcript of a stored conversation reads the sources of a page with one query, and its text parts have no marker. The log line of an answer has the slugs.
- **A draft keeps its markers.** An admin reads a draft answer with its `[ADMIN: ...]` markers, and the `[SOURCE: ...]` lines stay in the text in the same way. The admin removes them before the answer is sent.
- **The stored answer keeps its marker.** The SDK stores the text of the model. Code removes the marker at each read. The stored row is the record of what the model wrote (ADR 0028).
- **The eval `answers`.** Eight questions through the path of the chat. The fields `names_source`, `source_exists`, and `source` are checked by code. The run stores the slugs of the block next to the sources, so a failure shows whether the search missed the article or the model did not name it. `AssistantRun` holds the run code of the evals `assistant` and `answers`.
- **Two audiences.** `apply-to-drive` and `a-rejected-application` had the audience `driver`. An applicant is a rider, and the driver app needs the role of a driver. So no applicant could read them, and the user app could never retrieve them. While `knowledge.md` held the rule of the driver application, the model still had it. Its removal made the defect visible. The two articles now have the audience `all_users`.

The runs, on 2026-12-23, with `claude-sonnet-5-5`:

- The eval `answers` (8 cases): in runs 76 to 78, `names_source` passed 24 of 24, `source_exists` 21 of 21, and `source` 21 of 21. So each answer that must name a source named an expected article, and the question about trips only named no source in 3 of 3 runs. 7, 6, and 6 of 8 cases passed: each failure was `max_words`.
- Run 75 had the format rules of ADR 0034 and 5 of 8 cases passed: three answers added what to do when a step fails, or how to complain. Rule 4 of the format now forbids it unless the message asks. Sara's case passed in 3 of 3 runs after the change. The case with a trip and an article, `layla-final-fare-attached`, stayed above 120 words in 3 of 3 runs, with 135 to 163 words.
- The eval `assistant` (24 cases, runs 72 and 79): 17 cases passed before, and 19 after. Each answer was plain text: the two lists of ADR 0034 are gone. Five answers were above 120 words, against six before. The input tokens changed by +5.8%. 13 of 24 answers named a source that the user can open.
- The instructions of a direct answer in the user app grew from 11,327 to 12,670 characters: the rule of the marker, one example, and two format sentences are more text than the rules that left.
- The draft set (drafts 82 to 89, against 74 to 81): 7 of 8 drafts named a source, and the draft to a question that is not about Oktopus named none. The draft to the rejected applicant had the steps of the article for the first time. One draft put its text between the tags `<draft_answer>` of the examples.

## Considered Options

- **Structured output, with the text and the sources as two fields.** Rejected: the answer is a stream of text, and the chat shows each part while the model writes it. An object can be read only at the end.
- **Each retrieved article as a source, with no word of the model.** Rejected: the block has three articles, and the answer often uses one. A source that the answer did not use sends the reader to a wrong page, and "the answer names its source" has no meaning.
- **The title of the article in the text.** Rejected: the model translates a title, and an admin can change it. The slug is the name of the file.
- **A link that the model writes.** Rejected: a link is text of the model. It can point anywhere.
- **The check "the source was in the block of this turn" now.** Not now: the check "it exists and the reader can open it" stops each invented slug and each slug of an admin policy in the user app. Module 13 adds the check of the block of the turn.
- **Keep the rules in `knowledge.md`, and correct the wrong sentence.** Rejected: a rule in two places drifts. The wrong sentence is the proof.
- **Hide the marker line in the stream now.** Not now: Module 14 streams an answer with its sources. Until then, the text parts of the stream show the line while it arrives, and the `finish` part has the sources.

## Consequences

- A source that the app shows always exists, and the reader can open it. A source is not a proof that the answer agrees with its article. In one run, an answer said "You paid 90.40 AED when you booked" with a correct source: the article says that the estimate is reserved when a driver accepts. Module 24 adds a judge for this.
- A rule of Oktopus has one text that the model reads: the help article. A change of a rule is a change of an article, and its owner reviews it. `SupportInstructionsTest` fails when a removed rule comes back to the instructions.
- A question that no article answers gets "I do not have this information", also for a rule that the instructions held before. Module 11, Lesson 4 measures these questions.
- Each new article needs an audience that each of its readers can read. `HelpArticleFilesTest` holds it for the driver application.
- The stream shows the marker line until Module 14. A client that shows the text parts as they arrive shows `[SOURCE: ...]`.
- The answer that needs a tool result and an article is the longest answer. The word limit fails most often there, as in ADR 0021.
- A draft can copy the tags of an example. Nothing checks the draft text yet.
- The conversation summary reads the stored answers with their markers. Nothing measured what it does with a fact from an article.

## Note (ADR 0041)

Since Module 13, code shows a source only when the reader can open the article and the turn retrieved a chunk of it. A source of a new answer has the section of its nearest chunk. Rule 12 now says that a source is an article that gives a fact of the answer, and that an article that the model read and that does not answer is not a source. A refusal has the marker `[NO_ANSWER]` and no source.

## Note (ADR 0048)

Since Module 14, Lesson 4, the text parts of the stream have no marker, and each source is a `source-document` part before the `finish` part. The two consequences about the marker line in the stream are corrected.
