# The assistant has the block and the search tool, and a retrieval mode changes the prompt, the tools, and the instructions together

Since ADR 0034, code searches the help articles before each prompt. Since ADR 0042, the model can search too. Three problems stayed:

- **Many blocks have no use.** In the script `omar-long`, 19 of 25 turns get a block, with 24,256 estimated tokens. Three of these turns ask for a rule or a reason. The other 16 blocks have 78% of the tokens. By estimate, they are 10% of the cost of the conversation.
- **A block that is not necessary can change the answer.** Omar asked "How far was that trip?". The block had `a-different-route`. The answer gave the distance, then it explained the fare, and it showed that article as its source.
- **The two ways could not be compared.** With `support.articles.context.limit` at 0, the instructions and the description of the tool still said that code already searched.

The assistant keeps the block and the search tool. `support.articles.mode` (`RetrievalMode`) selects `block`, `tool`, or `block_and_tool`, and `block_and_tool` is the default.

- **One mode, not two switches.** It replaces `support.articles.tool.enabled`.
- **The mode changes four things together:** the block of the prompt, the tool set, the part of the instructions about the search, and the texts of the search tool. Each of them asks the enum.
- **`tool` has its own instructions** (`tools-articles-tool.md`): code did not search, search before you state a rule, and refuse only after a search. The shared rules do not change. The text for `block_and_tool` is the text of ADR 0042.
- **The reserved tokens follow the mode.** `block` reserves the maximum of the block. `tool` and `block_and_tool` reserve the budget of the turn (ADR 0043), because the searches can fill it with no block.
- **The access rule does not change.** Each search has the audience of the channel, in each mode.
- **The rule of the selection was written before the runs.** A mode that loses an expected source is not the default. From the other modes, the cheapest is the default.

Measured on 2026-12-25 with `claude-sonnet-5-5` and the 39 cases of the eval `answers`, one run of each mode, one after the other:

| | `block` (run 157) | `tool` (run 158) | `block_and_tool` (run 159) |
|---|---|---|---|
| `source` | 17 of 21 | 20 of 21 | 21 of 21 |
| `answer_has` | 16 of 16 | 15 of 16 | 16 of 16 |
| `refuses` | 38 of 39 | 36 of 39 | 38 of 39 |
| `source`, group `unseen` | 0 of 3 | 3 of 3 | 3 of 3 |
| Cases that searched | no tool | 36 | 2 |
| Steps | 1.51 | 2.18 | 1.54 |
| Input tokens of a case | 11,842 | 17,701 | 13,310 |
| Cost of a case, with an equal cache | $0.0062 | $0.0071 | $0.0067 |
| Median time to the first text | 0.8 s | 3.6 s | 1.3 s |

- **`tool` did not miss a search.** It searched for each of the 36 cases that need one. In two more runs of the groups `answered` and `long` (runs 160 to 163), it searched in 26 of 26.
- **`tool` lost `adel-trip-to-another-city` in 3 of 3 runs.** The model wrote "Can I take a trip from Dubai to Abu Dhabi or outside the city?". The added words moved the correct chunk from 0.353 to 0.343, below the minimum similarity of 0.35. The answer was a refusal.
- **For a conversation about data, `tool` is cheaper.** In `omar-long`, one run of each mode, turns 2 to 25 cost $0.4429 with `block_and_tool` and $0.3759 with `tool`: 15% less, and 13% without a turn whose cache rate came from a refused summary. Each check of a fact passed in the two modes. 11 turns showed a source with `block_and_tool`, and 6 with `tool`.

## Considered Options

- **`tool` as the default.** Rejected: it loses a source, it costs more for a question about a rule, and the user waits for one more step. It is the cheaper way for a chat that is mostly about data.
- **`block` as the default.** Rejected: it cannot find a subject that only a tool result gives.
- **A small model that decides if a message needs a block.** Not now: the gate of ADR 0045 can do this with the mode `written`. It adds a request before the first text of each message, to save tokens that cost approximately $0.003 for each turn.
- **A higher minimum similarity, to remove the blocks with no use.** Rejected: ADR 0041 measured that it removes blocks that answers need. Adel's chunk has 0.353.
- **One text of instructions for the three modes.** Rejected: a text that is correct for each mode says nothing about the search of code, and the model needs that fact to decide.

## Consequences

- A message about data still pays for its block, and the block can add a rule that no one asked for.
- A new way of retrieval is a new case of `RetrievalMode`, with its part of the instructions. The tests hold the parts of each mode.
- `SUPPORT_ARTICLE_TOOL_ENABLED` has no effect now. Use `SUPPORT_ARTICLE_MODE=block`.
- The version of an eval run of `answers` has the mode, so its value changes with this record. The text of `block_and_tool` did not change.
- With `tool`, the eval `retrieval` gives an error for each case: it measures the block.
- Run the three modes again after a change of the model, of the search (Module 15), or of the mix of the questions.
