# The retrieval has a recall for its candidates and a mean reciprocal rank for its order, and both read the passage

Since ADR 0036, the search of the help articles has a question set and a hit rate. Two problems stayed:

- **The hit rate hides the position.** For the groups `answered` and `long`, `hit_at_k` is 80 of 81. The passage that answers the question is the first chunk in 45 of 61 questions. For `majid-application-wait-ar`, `hit_at_k` passes with a different chunk of the article at position 3. The passage is at position 10, and the block has 8 chunks. `hit_passage` finds this miss, and it does not say how far the passage was.
- **The set had one question with an exact term.** 1 of 113 questions had a code. So no score could say if the search finds a code or a message that a user copies.

The retrieval has a recall for its candidates and a mean reciprocal rank for its order, and both read the passage.

- **The rank of the passage.** Each case with a passage stores `passage_rank`: the position of the first chunk that holds the passage, in the chunk search with the minimum similarity of the configuration and with no limit of the block. It is null when the search does not return the chunk.
- **Recall at 5, 10, and 20** is the share of the cases whose passage is in the first chunks. It measures a stage that collects candidates.
- **The mean reciprocal rank** is the mean of 1 divided by the rank, with 0 for an absent passage. It measures a stage that orders the candidates.
- **Metrics are calculated, and not stored.** An eval with the interface `HasMetrics` gives its metrics from the stored answers of its cases. `ai:eval`, `ai:eval:show`, and `ai:eval:compare` print them for each group, with no new column.
- **The group `exact`.** It has 14 questions with an exact term: codes, messages of the app, a code with a wrong letter, and two controls whose term no article of the app has. `QuestionSetTest` checks each term against the articles.

The baseline, on 2026-12-26 with `voyage-4`, the minimum 0.35, and 93 chunks (run 173):

| Group | Passages | Recall at 5 | Recall at 10 | Recall at 20 | Mean reciprocal rank |
|---|---|---|---|---|---|
| `answered` | 48 | 45 | 47 | 47 | 0.798 |
| `long` | 13 | 13 | 13 | 13 | 0.962 |
| `exact` | 12 | 12 | 12 | 12 | 0.958 |

The vector search puts the passage first in 11 of 12 questions of the group `exact`. So an exact term is not a failure of the search of Oktopus today.

## Considered Options

- **The hit rate only.** Rejected: it does not change when a stage moves the passage from position 1 to position 8.
- **The rank of the article.** Rejected: an article can have many chunks, and only one of them has the answer. The rank of the article stays in the stored answer.
- **A metric with grades of relevance (nDCG).** Rejected: it needs a grade for each chunk of each question. The set has one passage for a question, and one person writes the labels.
- **A judge model that grades each chunk.** Rejected: it costs a request for each chunk, and it is a second model that can be wrong. The passage is a text that code can compare.
- **New columns for the metrics.** Rejected: the stored answer has the rank. A stored number does not change when the definition of the metric changes.

## Consequences

- A new stage of the search has its own number: recall for a stage that collects, and the mean reciprocal rank for a stage that orders. Read each group alone.
- A question that accepts two articles has no passage, so it is not in the metrics. This is 20 of the 81 questions of `answered` and `long`.
- The dataset has a new version, so the evals `retrieval` and `answers` have one too. A run of the old version compares case by case, and not by its total.
- `ai:eval:compare` prints the metrics, and its verdict does not read them. A person decides if a worse rank is a regression.
- With 61 questions, one question is 1.6 points of the recall. A change of one question is not a result.
