# The instructions of an agent are built from parts for the channel and the task

After ADR 0020, the tools of a run were the tools of its channel and its task. The instructions were not. Each run of `SupportAgent` read one file of 11,289 characters. A rider who asked one question read the tools of a driver, the tools of a draft, the rules of the draft markers, and three examples of draft answers: 3,743 characters, a third of the file, that the run could not use.

The eval got two checks that code can read: `plain_text` (no heading, no list marker, no bold, no table row) and `max_words` (120 words, the format rule of the apps). Three eval runs of the one file (runs 21, 22, and 23) passed 17, 16, and 19 cases of 21. `max_words` failed in 10 case runs of 63, and `plain_text` in 1. The long answers explained a fare. They copied the sentences of the first example, a draft answer of 86 words (107 with the text of its marker), and its last line: "The trip in the app shows the estimate, the final fare, and the payments."

The instructions are now parts in `Modules/Support/resources/prompts/support-agent/`. `SupportInstructions::for($channel, $task)` joins the parts of one combination in this sequence:

1. `role`, `rules`, `knowledge`, `tools`: the parts of each combination.
2. The tools of the channel: `tools-user-app` or `tools-driver-app`.
3. For a draft, the tools of a draft: `tools-draft-user-app` or `tools-draft-driver-app`.
4. The rules, the examples, and the format of the task: `rules-answer`, `examples-answer`, `format-answer`, or the three parts of a draft.

- The knowledge is a block of data between `<oktopus_rules>` tags, and the rule that limits the model to it names the block. The text of a user stays between `<support_request>` tags.
- The facts of one request are in the prompt, between `<request_context>` tags: the moment, the app, and the role (`RequestContext`). The date is not in the instructions: it would change their text each day.
- A direct answer has two examples of a direct answer: a fare and a list of trips, from real answers to questions that are not in the eval dataset.
- The prompt has no reminder line after the text of the user. Variants C and E measured it, and it changed nothing beyond the noise.
- `UserText` removes the tags of each delimiter from the text of a user, from one list (`UserText::Delimiters`): `support_request`, `request_context`, `oktopus_rules`, `example`, `answer`, `draft_answer`, and `triage_summary`. A user cannot write a block that a rule refers to by its name.
- Each combination has its own version. An eval run stores the version of the user app and the answer task. A draft stores the version of its channel and the draft task.

A variant is one state of the instructions and the prompt. Five variants were measured, with three eval runs each. The notes of the eval runs name a variant "layout":

| Variant | Cases passed | `max_words` failed | Input tokens of a run |
|---|---|---|---|
| A: one file | 17, 16, 19 | 10 of 63 | 246,798 to 246,900 |
| B: the parts, without a reminder | 18, 16, 16 | 13 of 63 | 219,205 to 219,248 |
| C: B and the reminder line | 19, 18, 16 | 10 of 63 | 219,794 to 219,853 |
| D: C and a fare example of 96 words in place of 118 | 21, 19, 19 | 4 of 63 | 217,935 to 218,093 |
| E: D without the reminder line | 20, 19, 19 | 5 of 63 | 217,336 to 217,384 |

Variant B changed the sequence of the parts and the examples together, and its new fare example had 118 words. So B does not show the effect of the sequence alone: it shows that the new sequence with that example was not better than the one file. The reminder line is the clean test of position: the last line of the prompt, with no other change. It did not change the count beyond the noise of three runs (C against B, and E against D). The length of the example did (D against C). D and E differ by one failure in 63, and two runs of one layout differed by up to three. So the reminder line has no measured effect, and it costs 14 input tokens in each step. Oktopus keeps E: the parts, the delimiters, and the short examples, without a reminder.

## Considered Options

- **One file for each run.** Rejected: each run pays for the text of the other channels and of the other task, and a rider reads the rules of a draft.
- **One complete file for each combination.** Rejected: four copies of the role, the rules, and the knowledge. A change of one rule is four changes, and a copy that someone forgets is a different rule.
- **The rules in the prompt only.** Rejected: the prompt changes with each request. The rules are the stable text of the agent, and Module 8 caches the stable start of a request.
- **A reminder line after the text of the user.** Measured, and rejected: C and E show no effect beyond the noise, and the line costs tokens in each step.
- **A reminder for each rule.** Rejected: ten reminders are a second copy of the instructions, with the same problem of position.
- **A different sequence of the parts as the fix of the word limit.** Not shown: variant B, with the new sequence and a fare example of 118 words, failed the word limit as often as the one file, inside the noise. No variant measured the sequence alone.

## Consequences

- A rule is in one file. A change of it is one diff with one review, and it changes the version of each combination that uses it.
- A new part enters the sequence by how often it changes: a part of each combination before a part of a channel, and a part of a channel before a part of a task. The facts of a request are never a part.
- A new tool in a set needs its line in the tool part of that set. `SupportInstructionsTest` checks that the instructions of each combination name each tool of its set.
- A new delimiter needs its name in `UserText::Delimiters`. `UserTextTest` reads the tags of the prompt files and fails when one is not in the list.
- An example is text that the model copies. An example of a direct answer comes from a real answer that passed the checks, to a question that is not in the dataset: an eval case in the instructions would show the model its own expected answer.
- The word limit still fails in 5 case runs of 63, with 121 to 135 words. Four of the five are answers about a fare: `omar-fare-rule`, `layla-airport-attached`, and `hassan-last-trip`. `max_words` holds it in each eval run. Three runs are the least: one run cannot show a rule that fails in one case run of thirteen.
- A draft reads the draft parts, and not the tools of the other channel. On the draft set of eight support requests, the input tokens fell from 92,458 to 90,766 (−1.8%). Each draft had the same number of markers as before. One draft of eight was above 120 words, against two before: eight drafts are too few for a result. `support:draft-set` measures the drafts again when a part of a draft changes.
- `SupportRequestTriageAgent` keeps its one file: it has one channel and one task.

## Note (ADR 0035)

Since Module 11, the knowledge is the block `<oktopus_terms>`, not `<oktopus_rules>`. It holds the terms of Oktopus only. The rules are in the help articles, which the prompt holds (ADR 0034), and rule 2 of the instructions names the two blocks. The delimiter list has `oktopus_terms` in place of `oktopus_rules`.
