# The block has 5 chunks, and the parent text of its best chunk is a mode that is off

A chunk is a part of an article (ADR 0037), so a correct chunk can miss the next step. Majid asks: "I sent my driver application today. What occurs until I can take my first trip?" The best chunk is the section "The decision". The section "The review" is at position 5, and the block had 4 chunks. In 4 of 4 answers, the assistant did not say what the admin checks, and it did not search.

A known technique is parent text: the search finds a small chunk, and the prompt gets the larger text that the chunk came from. The usual parent is the section. In Oktopus, a chunk is already one complete section or several: only 1 of 36 articles has a divided section.

The block has 5 chunks. Parent text is a mode, `support.articles.parent.mode`, and the mode is `none`.

- **Three modes** (`ParentTextMode`): `none`, `neighbours` (the chunk before the best chunk, and the chunk after it), and `article` (each other chunk of its article). An article that does not fit the block gives the neighbours.
- **Only the best chunk brings text**, after the reranker. The passage is first for 51 of 61 questions, so the text around a later chunk is usually about a different subject.
- **A match never goes out.** The found chunks are in the block first. Parent text uses the room that is left below `context.max_tokens`.
- **The query has the access rule of the search** (`readableIn()`, ADR 0047). It also reads only the chunks of the ingestion that made the best chunk.
- **Parent text is no evidence.** It has no similarity and no score, and `is_parent_text` is true. It gives no section to a source.
- **In the budget of a turn (ADR 0043), it counts as tokens and not as chunks.** The article of Majid has 8 chunks, and they would take the room of a search of the model.
- **Only the block of a message gets it.** A result of the search tool stays in each later step, so it has the found chunks only. The drafts and a divided message (ADR 0053) get none.

Measured on 2026-12-28. The rule came before the runs: select the smallest setting that gains answers in the group `around` and loses no check of the eval `answers`. With no gain, change nothing.

| Setting | `hit_parts` of `around` | Mean block | Largest block | Answers to Majid with the review |
|---|---|---|---|---|
| `none`, block of 4 (run 254) | 7 of 8 | 778 | 1,366 | 0 of 4 (runs 251 to 253, and 259) |
| `none`, block of 5 (run 255) | 8 of 8 | 893 | 1,546 | 3 of 3 (runs 265, 267, and 270) |
| `neighbours`, block of 4 (run 257) | 8 of 8 | 908 | 1,694 | 4 of 4 (runs 260 to 262, and 266) |
| `article`, block of 4 (run 258) | 8 of 8 | 1,043 | 2,367 | 3 of 3 (runs 264, 268, and 269) |

- **The three settings correct the answer.** The block of 5 is the smallest, and each of its chunks has a score of the reranker.
- **The 39 older cases of `answers`** with a block of 5 (runs 271 to 277): `source` 21 of 21, `answer_has` 16 of 16, and `refuses` 38 of 39. Run 186, with a block of 4, has the same numbers. `max_words` is 32 of 39 against 33. The new failure has a block of 1 chunk, so the setting is not its cause.

## Considered Options

- **The parent section.** Rejected: it changes 1 of 36 articles.
- **The parent of each chunk.** Rejected: with complete articles, 14 of 108 blocks were above the maximum of 2,500 tokens.
- **Larger chunks.** Not selected in ADR 0039: a larger minimum gained 2 passages of 62, lost 1 or 2 first places, and made the block 15% to 21% larger.
- **An overlap.** Rejected in ADR 0038: it repeats text in each chunk, and it does not know where a section starts.
- **A block of 6 chunks.** Rejected: it has no gain against 5, and the mean block has 988 tokens.
- **A tool that reads an article.** Not built. The model must know first that its text is not complete, and Majid's answers show that it does not.

## Consequences

- One question gave the reason for the change. The cost is 115 estimated tokens in the mean block. When `hit_parts` of `around` does not change with 4 after a change of the articles, set 4 again.
- A missing chunk behind position 5 stays missing. The mode `neighbours` finds it when it is next to the best chunk. Measure the modes again when articles get many more sections.
- The code of the modes has fast tests, and no user reaches it.
- The fields of the eval `answers` passed for the incomplete answers to Majid. Only `hit_parts` and a person saw the missing half. Module 24 adds a judge.
- The drafts use the limit of the block, so they have 5 chunks too. The block of a divided message keeps 4.
