# A chunk is embedded with the title and the heading above it, it stores its section and its chunker, and its size comes from the question set

The chunker of ADR 0038 makes a chunk at each heading. On the 36 help articles it made 164 chunks with a median of 96 estimated tokens, and 59 of them were below 80. Four articles have a short section "The cost", with almost the same words and no name of the subject. The vector of a chunk came from the words of the chunk only. So the first chunk of a question was from a correct article for 62 of 81 questions, against 72 with the fixed-size chunks before them.

A chunk is embedded with the title and the heading above it, it stores its section and its chunker, and its size comes from the question set.

- **The context header.** The embedding model gets "title > heading", an empty line, and the content (`ChunkData::textToEmbed()`). The header is not in the content: the block of the prompt already has the title.
- **The minimum.** A chunk below `support.articles.chunks.min_tokens` joins the chunk after it, and the last chunk joins the chunk before it. Two chunks that are above the maximum together stay apart.
- **The metadata.** Each column has a reader. `heading` and `anchor`: the section of a search result, so an app opens the article at the section. `section_position`: the block of the prompt writes the heading of a divided section one time. `chunker`: the name and the settings of the chunker (`ChunkerVersion`). The audience is a column since ADR 0037.
- **Only the chunks of the current chunker are in the search.** `HelpArticleChunk::searchable()` has this condition, and `support:articles:status` names each article whose chunks came from an old setting.
- **The sizes come from a table.** `support:articles:measure` with `--chunk-max` and `--chunk-min` divides the articles again, embeds the chunks into an index in memory (`SearchChunksInMemory`), and scores the question set. It writes no row.

The selection, on 2026-12-24, with `voyage-4` and the question set of 95 questions: a maximum of 400, a minimum of 120, a limit of 4 chunks, and a minimum similarity of 0.35. It gives 94 chunks.

| Index | Limit | `hit_at_1` | `hit_at_k` | `hit_passage` | `empty` | Mean block |
|---|---|---|---|---|---|---|
| Fixed size, 1,000 characters, with the title | 4 | 72 of 81 | 79 of 81 | 59 of 62 | 9 of 14 | 1,106 |
| Markdown, no header, no minimum (ADR 0038) | 5 | 62 of 81 | 80 of 81 | 55 of 62 | 6 of 14 | 636 |
| Markdown, with the header, no minimum | 5 | 63 of 81 | 79 of 81 | 59 of 62 | 8 of 14 | 599 |
| Markdown, with the header, minimum 120 | 4 | 69 of 81 | 80 of 81 | 59 of 62 | 9 of 14 | 764 |

The eval `answers`: 16 of 20, and 5 of 5 for the group `long`. The eval `assistant`: 19 of 24, the score of the run in Module 12, Lesson 1.

## Considered Options

- **No minimum.** Rejected: 6 fewer first places, and no gain at the passage.
- **A minimum of 160 or 200.** Not selected: it gains 2 passages of 62, loses 1 or 2 first places, and the block has 15% to 21% more tokens. A difference of 2 questions is below what the set can show.
- **The fixed size.** Rejected: 3 more first places, the same hit rate of the passage, and 45% more tokens in the block. It also cuts tables and lists (ADR 0038). The prompt gets 4 chunks, so the first place matters less than the passage.
- **A context sentence that a model writes for each chunk.** Not used: it costs a model request for each chunk of each ingestion, and the articles have a title and headings that an admin wrote. Measure it for documents with no headings.
- **The title in the stored content.** Rejected: the block gives the title of an article one time, and the content would repeat it for each chunk.
- **A tag for each section in the block.** Rejected: almost each chunk starts with its heading, so the tag repeats it and costs tokens. The block writes the heading only when the chunk does not have it.
- **The metadata in one JSON column.** Rejected: a column has a type, and the queries of the search and of the status read `chunker`.
- **The audience by a join.** Rejected in ADR 0037: the filter and the vector are in one table.
- **A chunk size from an article on the web.** Rejected: it was measured on different documents, with different questions.
- **A second set of rows for each setting.** Rejected for the measurement: a mistake would put a test setting in the search of a user.

## Consequences

- After a change of the chunker or of its settings, the search finds no chunk until the ingestion ends. Run `support:articles:ingest` directly after the deploy. For 36 articles in one process, it took 24 to 62 seconds. A set of documents with a long ingestion needs two complete indexes and a switch.
- A changed title makes each vector of its article new. The title is a part of the content hash, so the import sees it.
- The context header is not a part of `ChunkerVersion`. After a change of `ChunkData::textToEmbed()`, run `support:articles:ingest --all`.
- An article that now has fewer chunks keeps its old rows at the last positions. The search does not find them, because they have the old chunker. An article that gets shorter with the same chunker still leaves a chunk that the search finds. Module 12, Lesson 4 corrects this.
- One table of 4 chunk sizes costs 4 embeddings of all articles: approximately 50,000 tokens, $0.003.
- An app must give each heading of the body the anchor `Str::slug()` of the heading. A test holds that no article has two sections with one anchor.
- `hit_at_1` is still 3 questions below the fixed size. Module 15 adds a keyword search and a reranker for the rank.
- `context.max_tokens` stays 2,500, so the context limit of a conversation does not change. The largest block of the question set has 1,286 tokens.

## Note (ADR 0040)

Since Module 12, Lesson 4, `HelpArticleChunk::searchable()` has no condition on the chunker. An ingestion deletes the old chunks of its article, so the condition is not necessary, and the search is not empty after a change of a setting. `support:articles:status` still names each article whose chunks came from an old setting. A change of the context header changes the text hash of each chunk, and it still needs `support:articles:ingest --all`.
