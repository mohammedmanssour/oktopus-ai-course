# For a cancelled trip, code searches the help articles, and the result of the trip tool has the rule

Since ADR 0042, the model can search the help articles with its own query. It decides when to search. Since ADR 0043, the block of a prompt has 8 chunks. One type of question still got no rule:

- **The block holds a near article.** Walid asks "Will Oktopus take money from my card for my last trip?". He cancelled trip 275 before a driver accepted it. The article `cancel-a-trip` has the rule: a cancellation costs nothing. The search with his words finds articles about payments, and one of them, `the-reserved-amount-on-your-card`, names a cancellation.
- **The model did not search.** In 3 of 3 runs (runs 121 to 123), the answer gave the state of the trip and named the near article as its source. The answer was not false. It did not give the rule that the rider asked for.
- **A rule in the instructions did not change this.** A new line in `tools-articles.md` told the model to search when no article in the block has the event of the tool result as its subject. The case failed in 3 of 3 runs (runs 113 to 115), with no search.
- **A line in the tool result changed it, but not in each run.** The result of a cancelled trip told the model to search when the block has no article about the cancellation reason. The case passed in 3 of 4 runs (runs 124 to 127).

For a cancelled trip, code searches the help articles, and the result of the trip tool has the rule.

- **Code knows the subject.** The trip has a cancellation reason. `LookupTrip::ruleQuery()` has one fixed query for each reason. The query has no word of the user and no data of the trip.
- **The search is the search of the tool.** `LookupTrip` calls `RetrieveHelpArticles` with the channel of the rider, so the audience filter of ADR 0042 applies. It asks for 2 chunks (`LookupTrip::RuleChunks`).
- **The budget of the turn applies.** The chunks go through `TurnChunks`. A chunk that the turn already has is not sent again, and a chunk above the budget is left out. When no chunk is new, the result is the trip only.
- **It is not a search of the model.** `TurnChunks::addSearch()` has the argument `byCode`. The model can still search 2 times, and the log counts only its searches.
- **A source is shown as before.** The chunks are chunks of the turn, so the check of a source (ADR 0041) knows them.
- **Only with the search tool on.** `ToolSet` gives the trip tool the `TurnChunks` of the run when `support.articles.tool.enabled` is on (since ADR 0046: when the retrieval mode has the search tool). With the tool off, the result is the result of ADR 0019.
- **The maximum of a result** goes from 1,400 to 3,900 characters (`LookupTrip::MaxResultCharacters`).

Measured on 2026-12-25 with `claude-sonnet-5-5` and the eval `answers`:

| | Before | A line in the result | The search by code |
|---|---|---|---|
| `walid-last-trip-money`: `source` | 0 of 3 (runs 121 to 123) | 3 of 4 (runs 124 to 127) | 4 of 4 (runs 129 to 132) |
| The group `unseen`: `source`, in 3 runs | 6 of 9 | 8 of 9 | 9 of 9 |
| All the cases: `source` | 20 of 21 (run 111) | 21 of 21 (run 127) | 21 of 21 (run 132) |
| All the cases: cases that searched | 3 | 5 | 2 |
| Rania's turn | 4 steps, 34,761 input tokens | 4 steps, 34,885 | 3 steps, 25,818 |
| Walid's turn | 3 steps, 27,920 input tokens | 4 steps, 38,448 | 3 steps, 28,380 |

- The eval `assistant` (run 133): 19 of 24 cases passed, and `tools` 19 of 19. Each of the 5 failures is `max_words`.
- For the three cases whose block has the article (`fadi-did-not-cancel`, `malik-last-trip`, `hana-last-trip-did-not-take-place`), the search by code found no new chunk. Their turns have the same input tokens as before.
- The cases with a cancelled trip do not search now. The two cases that searched in run 132 are `sara-last-trip-went-well` (a payment that failed) and `hassan-driver-payout`.

## Considered Options

- **A stronger rule in the instructions.** Rejected: it was measured, and it changed nothing. The model reads the instructions before it knows the trip.
- **A line in the tool result that tells the model to search.** Rejected: the model searched in 3 of 4 runs. Each search is one more step: 38,448 input tokens against 28,380. The decision stayed with the model.
- **A block of 15 chunks.** Rejected: the case passed with 15 chunks, for 25% more cost of each question (ADR 0043).
- **A search by code for each state of a trip.** Not now: the cases with a payment that failed already search in each run. Each fixed query is one more text to keep correct. Add one when the eval shows a case that needs it.
- **One chunk for each reason.** Rejected: the two nearest chunks of the reason `no_driver_accepted` have the same similarity. The second chunk costs approximately 250 tokens.
- **A different expected source for the case.** Rejected: the near article does not give the rule.

## Consequences

- The result of a cancelled trip can have 2 chunks more: approximately 500 estimated tokens in each later step. In Walid's turn, the input grew by 460 tokens.
- A cancelled trip costs one search of the chunks. The vector of each fixed query is in the cache after the first search, so the embedding provider gets no request.
- When the search fails, the result is the trip, and `RetrieveHelpArticles` writes a warning to the log. The model can still search.
- A new cancellation reason needs a query: `ruleQuery()` is a `match` with no default, so the static analysis finds the missing reason.
- The fixed queries depend on the help articles. When an article about a cancellation changes, run the group `unseen` and the group `data` of the eval `answers`.
- The text of a tool result changes the answers, and the version of an eval run does not name it. Compare runs before and after this commit by their date.
- The trip tool of the driver app (`LookupDrivenTrip`) does not search. No case of the eval measures a cancelled trip of a driver.

## Note (ADR 0050)

Since Module 15, the embedding provider can fail and a keyword search can answer. The tool then adds no rule: a chunk that shares a word with the fixed query can have the rule of a different cancellation reason.
