# The chunker of the help articles follows the blocks of the Markdown, and a table row is never apart from its header

The first chunker counted characters (ADR 0037): 1,000 for each chunk, with an overlap of 200. It knew nothing about the text. On the 36 help articles, `support:articles:chunks --all` counted the result:

- 5 of 67 chunks held rows of a table and not the header row of that table.
- 9 of 67 chunks held items of a list and not the whole list.
- In `a-refused-payment`, no chunk held the row of the code `authentication_required` together with the header row "Code, Meaning, What to do". The overlap of 200 characters was shorter than the distance between the two.

The eval `retrieval` did not see it: `hit_at_k` reads the article of a chunk, and the article was in the block.

The chunker of the help articles follows the blocks of the Markdown, and a table row is never apart from its header.

- **The blocks.** `MarkdownBlocks` parses the text with `league/commonmark` and its table extension. Each block has its type and its first and last line. The text of a block comes from the source by these lines, so a chunk is the text that the admin wrote.
- **The rules of `MarkdownChunker`.** A heading starts a new chunk and is its first line. A table is one block, and a table above the maximum is divided between rows, with the header in each part. A list is one block. A text that ends with a colon stays with the list or the table after it. A section above the maximum is divided between its blocks, and a paragraph above the maximum between its sentences. No chunk holds a heading only.
- **No overlap.** Each cut is at the end of a block, so the text on each side is complete.
- **The maximum is in estimated tokens.** `support.articles.chunks.max_tokens` is 400, the unit of the block in the prompt. It is a start value near the size of the chunks before it. Module 12, Lesson 3 measures it.
- **The passage.** A question of the question set can have `expected.passage`: the exact texts of its article that one chunk must hold together. The field `hit_passage` of the eval `retrieval` passes when one chunk of the block holds each of them. The label names no chunk, so it stays correct when the chunker changes.
- **The command.** `support:articles:chunks` prints the chunks of one article, or counts the chunks and the cuts of each article. It makes no request and writes nothing.
- **The property.** `HelpArticleChunksPropertyTest` runs on each article file: the chunks hold each line one time and in sequence, no chunk has a cut table or a cut list, and each chunk is at or below the maximum.

The result on the 36 articles, on 2026-12-24: 164 chunks, 0 with a cut table, and 0 with a cut list. Of the 26 passages of the question set, one chunk holds 26. With the fixed size, one chunk held 25.

The runs, on 2026-12-24, with `voyage-4`, the question set of 95 questions, the minimum 0.35, and the limit of 5 chunks:

- The eval `retrieval`, fixed size against Markdown. `hit_at_k`: 80 of 81 in the two runs. `hit_passage`: 25 of 26 in the two runs, with a different case that fails. `hit_at_1`: 72 of 81 against 62. `empty`: 9 of 14 against 6. The mean block of the group `long`: 1,535 estimated tokens against 819, and of the group `answered`: 1,443 against 675.
- The eval `answers` on the 5 cases of the group `long`: 5 of 5 in the two runs, and 35,079 input tokens against 32,416 (-7.6%).
- The question about the code `authentication_required`, three times with each chunker: each answer was correct. With the fixed size, the block also held the chunk with the header row.
- One ingestion of the 36 articles: 12,572 tokens against 10,996.

## Considered Options

- **A fixed size with a larger overlap.** Rejected: an overlap repeats text and does not know what a header is. A table that is longer than the overlap still has rows with no header.
- **A cut at each empty line.** Rejected: it keeps a table whole, but it cuts a list from the sentence that starts it, and a paragraph from its heading.
- **A cut at each heading, with no maximum.** Rejected: one long section gives one long chunk.
- **A splitter of a package.** Rejected for the help articles: the splitters of LLPhant and Neuron AI cut at a separator and count characters or words, and they do not know a table. `benbjurstrom/markdown-object` knows the structure of Markdown, but its version is below 1.0 (0.6.0, read on 2026-12-24), and it counts tokens with a tokenizer of a different provider. The rules of Oktopus are small, and a test holds them.
- **A model that selects the cuts.** Rejected: it costs a request for each article at each ingestion, and its result can change between two runs.
- **Regular expressions in place of a parser.** Rejected: a bar inside a cell, a list inside an item, and a `#` inside a block of code each need their own rule.

## Consequences

- `FixedSizeChunker` is no longer in the container. It stays for the comparison of Module 12, Lesson 3.
- After a deploy, run `support:articles:ingest --all`. The content hash of an article does not hold the chunker, so `support:articles:status` does not see that the chunks came from the old one.
- An article that now has fewer chunks than before keeps the rows at its last positions (ADR 0037). It does not occur in this change: each article has the same number of chunks or more.
- The chunker reads Markdown only. A new format needs its own reader of blocks.
- The rank of the search is worse until the chunks have a context: the first chunk of 10 more questions is from a wrong article. A short chunk does not say what it is about. The section "The cost" of `when-no-driver-accepts` is first for two questions about a different cancellation. The table "What you need" of `apply-to-drive` is in place 6 for the question "What do I need to start driving for Oktopus?". Do not deploy this change without Module 12, Lesson 3.
- The size of a chunk has a wide range: 21 to 394 estimated tokens. A section with one sentence is a chunk. Module 12, Lesson 3 measures the small chunks.
- One row of a table with its header, or one word, can be above the maximum. The chunker does not cut them.
- The chunks of a divided section after the first one do not hold the heading. Module 12, Lesson 3 adds the title and the heading to each chunk.
- Each stored score of the eval `retrieval` before this change has a different version: the version holds the name and the settings of the chunker.

## Note (ADR 0039)

Since Module 12, Lesson 3, `MarkdownChunker` also has a minimum size, and each chunk is embedded with a context header. `support:articles:status` now sees that chunks came from an old chunker, so `support:articles:ingest` needs no `--all` after a change of its settings.
