# An answer states a rule only from a chunk of its turn, a refusal has one form and a marker that code reads, and code shows a source only when the turn retrieved it

Since ADR 0037, the block of a question holds the nearest chunks of the help articles. For a question that no article answers, the search still finds chunks: they are about the subject, and they do not answer. Three problems stayed:

- **An answer with no answer had no form.** For "When do I get the money for the trips I drove?", the model said that it has no information. It then gave 40 to 50 words about the completion of a trip, and it named `start-and-complete-a-trip` as its source. This occurred in 3 of 3 runs. For a question about a tip, it named the article about support requests as its source, in 3 of 3 runs.
- **Absence became a rule.** No article names a tip. Two answers of six said "the tariff has no tip". No article names a platform fee for riders. Two answers of three said "Oktopus does not add a 20% platform fee". No article gives these rules.
- **Code could not see the difference.** The source existed, so `source_exists` passed, and the log line had a source. Nothing counted the questions that the help articles do not answer.

An answer states a rule only from a chunk of its turn, a refusal has one form and a marker that code reads, and code shows a source only when the turn retrieved it.

- **A near chunk does not answer.** Rule 2 of the instructions now says that the block holds the articles that are nearest to the message, and that a near article often does not answer it. The model reads what the message asks, and then looks for the article that gives that fact.
- **Absence is not a rule.** "An article that does not name a thing does not say that Oktopus does not have it." The model says that it does not have the information. It does not say that Oktopus has no such thing.
- **A refusal has one form.** One sentence that says which information the assistant does not have, and the line `[NO_ANSWER]` as the last line. No fact of a near article, no advice, no next step, no offer, and no source line. Rule 1 of the direct answer ("the trip in the app shows the estimate...") now applies only to a fact of a trip or of a payment.
- **A part of an answer is not a refusal.** When an article answers one part of the message, the model answers that part, names its source, and says in one sentence which part it does not have. It writes no marker.
- **A question about the data of the user is not a refusal.** A question about a trip, a payment, or an account is a question for a tool. An empty block says nothing about it. A safety report and a message that is not about Oktopus keep their own short answers (rules 5 and 6).
- **A marker, not structured output.** The answer is plain text in a stream, as in ADR 0035. `AnswerSources` reads `[NO_ANSWER]` in each position and in each case, removes it, and removes a marker that the output limit cut.
- **Code holds the rule "a refusal has no source".** When the marker is there, the answer has no source, also when the model named one. The instructions say it, and the code does not depend on them.
- **A source that the turn retrieved.** `AnswerSources::read()` takes the articles of the turn (`TurnArticles`). A slug that the reader can open and that has no chunk in the block of the turn goes to `unretrieved`. The app does not show it, and `LogAnswer` writes the warning "An answer named a help article that its turn did not retrieve.". An answer that code reads with no turn shows no source.
- **The section of a source.** A source of a new answer has `section`: the heading and the anchor of the nearest chunk of its article in the block. The app opens the article at this section. It is `null` when that chunk is before the first heading.
- **The flag reaches each reader.** `no_answer` is in the response of the questions route, in the `finish` part of the stream, and in the metadata of a message of the transcript. The app shows the way to a support request from the flag. The text of a refusal does not name this step: the assistant cannot send a support request, and the instructions do not hold the steps of the app.
- **The log of refusals.** The line "The model answered a question." has `no_answer`, next to the slugs of the block and the similarity of the first chunk. The lines with `no_answer` true are the questions that the help articles do not answer.
- **A draft answer has no refusal.** The reader of a draft is an admin. For a rule that no article gives, the draft has the marker `[ADMIN: no help article gives this rule: ...]`, and the admin writes the rule.
- **The eval measures the two errors.** `refuses` is a field of the evals `answers` and `assistant`. A case of the group `none` expects a refusal, with no source and 60 words at most. Each other case expects no refusal. `sources_retrieved` checks that the turn retrieved each named source. The question set has version 4, with 15 questions of the group `none`, and each one has a case.

The runs, on 2026-12-25, with `claude-sonnet-5-5`:

| Measure | Before (runs 17 to 19) | After (runs 25 to 27) |
|---|---|---|
| Questions of the group `none` with the form of a refusal | 0 of 15, in each run | 14 of 15, in each run |
| Questions of the group `none` with a source | 5 of 15, in each run | 1 of 15, in each run |
| Mean words of an answer of the group `none` | 53, 63, and 57 | 16, 17, and 17 |
| Refusals among the 16 cases that an article or a tool answers | no marker | 0 of 16 (run 25) |
| Refusals among the 24 cases of the eval `assistant` | no marker | 0 of 24 (run 28) |
| Input tokens of one question with no tool | 6,557 | 7,471 |

- In run 25, `source` passed 13 of 13 and `answer_has` 8 of 8: no score of a correct answer fell. `sources_retrieved` passed 30 of 30.
- The case that stays is `omar-platform-fee` ("Is the 20% platform fee added on top of my fare?"), in 3 of 3 runs. The answer gives the four prices of the tariff with a source, and then says that it has no information about a platform fee of 20%. By the rules, this is a part of an answer. By the label, it is a refusal. The owner of the help articles read the case again on 2026-12-25 and kept the label: the question is about the platform fee, and no rider article names it. So the answer is a missing refusal, and the case stays a failure of the score.
- The eval `assistant` passed 18 of 24 cases (run 28), against 19 of 24 (run 8). Each failure is `max_words`, with 121 to 157 words against a limit of 120.

## Considered Options

- **A higher minimum similarity.** Rejected: measured. An empty block for 14 of the 15 questions of the group `none` needs 0.50, and the hit rate at k of the group `answered` then falls from 98.5% to 77.9%. The similarity of a near chunk and of a chunk that answers are in the same range.
- **A second model that grades each chunk before the prompt.** Not now: it is one more request for each question, with its time and its cost, and the model that answers reads the same chunks. Module 15 measures whether the score of a reranker can make the decision.
- **Structured output with a field `answered`.** Rejected: the answer is plain text in a stream (ADR 0035).
- **A refusal text that code writes in place of the model.** Rejected: the sentence must name the missing information in the language of the user. Code has neither.
- **The refusal decided from the block, with no word of the model.** Rejected: code knows only an empty block and a failed search. 9 of the 15 questions of the group `none` have a block with chunks.
- **A source for each retrieved article.** Rejected: the block of the tip question has three articles, and none answers. A source that does not answer teaches the user not to open sources.
- **A refusal that names `send-a-support-request` as its source.** Rejected: the article gives the next step, not the answer. The app shows the step from the flag.
- **A next step in the text of the refusal.** Rejected: before this record, one answer said "If you want an admin to look at a request about this, tell me". The assistant cannot do this.

## Consequences

- A wrong refusal is now possible: a question that an article answers can get "I do not have information". It sends a user to the support team with a question that an article answers. The evals count it in each run, and the count was 0 of 40.
- A missing refusal is still possible: 1 case of 15 in each run. An answer of the wrong kind can state a rule about money, so Oktopus prefers the wrong refusal to the missing one.
- The check of the turn proves that the model got the article. It does not prove that the answer agrees with the chunk. Module 24 adds a judge for this.
- The source of a stored turn has no section. The transcript reads the articles of a turn from the stored prompt, and the block of a stored prompt keeps the slugs and not the rank of its chunks. `section` is `null` there.
- A stored answer from before this record has no marker. It reads as an answer. A source of such a turn is shown only when its stored prompt has the article in its block.
- `[NO_ANSWER]` is a second marker in the stream. A client that shows the text parts as they arrive shows it until Module 14.
- The new rules and the example add approximately 900 tokens to each request. The prompt cache holds them. They also take space from the context limit of a conversation.
- The fourth example of the direct answer was written by hand, against the practice of ADR 0021 to take an example from a real answer. A real refusal has the same form, so replace it when the form changes.
- A refusal depends on the search. When the search looks for the wrong subject, a question that an article answers gets a refusal. Module 13, Lesson 2 works on this.
- The draft set has no support request about a rule that no article gives. Nothing measured the new `[ADMIN: ...]` marker of a draft. No draft of the 8 had `[NO_ANSWER]`.

## Note (ADR 0048)

Since Module 14, Lesson 4, the stream removes `[NO_ANSWER]` from its text parts. The consequence about the second marker in the stream is corrected.

## Note (ADR 0052)

The score of a reranker is measured now. With a minimum score of 0.50, 17 of the 20 questions of the groups `none` and `off` get an empty block, and no passage is lost. It is not each question, so the model still decides, with the rules of this record.
