<?php

return [
    'questions' => [
        /*
         * The most questions one user may send in one hour.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_QUESTIONS_PER_HOUR', 20),

        /*
         * The most tokens, input plus output, that the questions of one user may use in one day.
         * A user at the budget gets a 429 until the next day starts, in the timezone of the app.
         *
         * An input token counts at its price, as a share of the input price of its model (BudgetTokens, ADR 0025).
         * With claude-sonnet-5-5, a token that the AI provider read from the prompt cache counts as 0.05, and a
         * token that it wrote to the cache counts as 1.25. An output token counts as one.
         */
        'daily_token_budget' => (int) env('SUPPORT_DAILY_TOKEN_BUDGET', 60000),
    ],

    'conversations' => [
        /*
         * The context limit: the most input tokens of one step of a conversation (ContextLimit, ADR 0022). A turn
         * whose first step is above it gets a 409 with the code `conversation_full`, and a run that grows above
         * it ends with an answer (LimitContext).
         *
         * The limit comes from a cost, not from the context window of the model. It has two parts (ADR 0034 and ADR
         * 0043): 17,000 tokens for the conversation, and 3,500 for the help articles of a turn
         * (`articles.turn.max_tokens`). A run has 5 steps at most (SupportAgent::MaxSteps), so one turn sends 5 times
         * the limit at most: 102,500 input tokens. With claude-sonnet-5-5, they cost $0.205 with no prompt cache. When
         * the first step writes the cache and the next steps read it, they cost $0.059, and they count as 29,725
         * tokens of the daily token budget: less than half of it.
         *
         * The part of the conversation was 12,000 until 2026-12-25. The start of a request (the instructions, the tool
         * definitions, and a prompt with no question) grew to 9,265 estimated tokens for a rider, so little of the 12,000
         * was left for the history. Measured on the script omar-long with 20,500: each of the 25 turns ran, and the
         * largest step sent 13,986 tokens. With 14,500, the same tokens reach the soft threshold (`warn_at`) from
         * turn 4: the client warns the user in 21 of 25 turns. With 20,500, it warns in none. Calculate again when the
         * step limit, the token budget, the model, the instructions, the tools, or the budget of the help articles
         * changes.
         */
        'context_limit' => (int) env('SUPPORT_CONTEXT_LIMIT', 20500),

        /*
         * The soft threshold, as a share of the context limit. Above it, the `finish` part of the stream has
         * `isAlmostFull` true, and the client warns the user.
         */
        'warn_at' => (float) env('SUPPORT_CONTEXT_WARN_AT', 0.8),

        /*
         * The newest turns of the history that compaction keeps whole: each word and each tool result
         * (CompactConversation, ADR 0023). A follow-up question, such as "and the one before it?", needs them.
         * Measured on the script omar-long: with 3, each follow-up question of the script (turns 11, 12, and 18)
         * found the turn that it refers to in the kept turns, and the context at turn 25 was 8,815 input tokens.
         * Each kept turn costs its tool results in each step, so measure again before you make it larger.
         */
        'keep_turns' => (int) env('SUPPORT_CONVERSATION_KEEP_TURNS', 3),

        /*
         * The most characters of the tool results of the kept turns (CompactConversation, ADR 0024). Above it, the
         * results of the oldest kept turn are removed first, and their tool calls stay. Measured on the script
         * omar-60: the kept results were 800 to 3,975 characters at the start of a turn, and 1,459 at most in
         * hassan-short. Turn 36 called LookupTrip 14 times, and its results made the next turn start at 133% of
         * the context limit. The first value was 5,000. With the estimate of the end of Module 8 (ADR 0022, the
         * note), two pages of ListTrips in the kept turns were 4,317 characters, and omar-60 was full before turn
         * 56. With 3,000, omar-60 reached turn 60, and the fact checks of omar-long and omar-60 passed (eval run
         * 56). A follow-up question whose result was removed calls its tool again.
         */
        'max_kept_result_characters' => (int) env('SUPPORT_CONVERSATION_MAX_KEPT_RESULT_CHARACTERS', 3000),

        /*
         * The threshold of a conversation summary, as a share of the context limit. After a turn, when the
         * estimate of the next first step is at or above it, SummarizeConversation summarizes the old turns that
         * have no summary yet. The estimate reserves the budget of the help articles of a turn: the next question
         * is not known yet, and it can bring a full budget (ContextLimit::estimateBeforeQuestion(), ADR 0034). Measured on the script omar-long: with 0.75, a summary was requested after 18 of 25
         * turns. The record of facts grows with each summary, so from turn 10 the context stayed above 0.75, and
         * a summary was due after most turns. A value near warn_at leaves no room before the warning.
         */
        'summarize_at' => (float) env('SUPPORT_CONVERSATION_SUMMARIZE_AT', 0.75),

        /*
         * The model that writes the conversation summary (ConversationSummaryAgent). The summary is a cost of
         * Oktopus, not of the daily token budget of the user. Measured on the eval conversation: with
         * claude-haiku-5-5, three runs passed each check, and 50 of 55 summaries passed the rules, for
         * approximately $0.01 for each run of omar-long. With claude-sonnet-5-5, each summary passed, but the
         * summaries cost $0.20 for one run, and the record had 48 facts in place of 26. Run ai:eval conversation
         * with the two models again before you change this value.
         */
        'summary_model' => env('SUPPORT_CONVERSATION_SUMMARY_MODEL', 'claude-haiku-5-5'),

        /*
         * The most notes of a conversation that keep their text (ConversationNotes, ADR 0024). Above it, the
         * oldest notes go: first the notes of the assistant, then the notes from a tool, which become pointers to
         * their tool calls, then the notes of the user. Measured on the script omar-60: with 15, the block was
         * 3,556 characters after turn 15 and 4,889 after turn 57, and each late check passed in three eval runs.
         * In a first run with 30, and without pointers for data that changes, the block was 5,794 characters
         * after turn 33. A larger value keeps more values and saves tool calls, but the block grows again.
         */
        'max_notes' => (int) env('SUPPORT_CONVERSATION_MAX_NOTES', 15),

        /*
         * The search question of a message (WriteSearchQuestion, ADR 0045): the text with which code searches the help
         * articles before the prompt. The prompt keeps the words of the user in each mode.
         */
        'search_question' => [
            /*
             * `own` (the words of the user), `joined` (the question of the turn before and the words of the user), or
             * `written` (a small model writes one complete question). Measured on the eval conversation, group
             * follow_up, with the search tool on, 12 follow-up questions for each mode: the answer had the expected
             * source in 12 of 12 with `own` and in 12 of 12 with `written`. The cost was equal, approximately $0.010
             * for each question. `written` had fewer steps (1.17 in place of 2.00), and one more model that can fail.
             * With the search tool off, `own` had the source in 0 of 12, and the two other modes in 12 of 12.
             */
            'mode' => env('SUPPORT_SEARCH_QUESTION_MODE', 'own'),

            /*
             * The model that writes the question in the mode `written` (SearchQuestionAgent). The user waits for it
             * before the first text of the answer, so it is the small model of the conversation summary.
             */
            'model' => env('SUPPORT_SEARCH_QUESTION_MODEL', 'claude-haiku-5-5'),

            /*
             * The most turns before the message that the small model reads. "And if it fails again?" can point to a
             * subject that is two turns back. Each turn is a question and an answer, with no tool result.
             */
            'earlier_turns' => (int) env('SUPPORT_SEARCH_QUESTION_EARLIER_TURNS', 2),
        ],

        /*
         * The days that a stored conversation stays after its last turn (ADR 0027). Each day,
         * support:conversations:prune deletes the older conversations with their messages, summaries, and notes.
         *
         * A stored conversation holds the questions of a user and the data of each tool result: trips, fares, and
         * payments. The business and the law decide this number, not the code: the data protection officer of the
         * company writes it down with its reason. 90 days lets a rider continue a conversation about a trip and a
         * refund of the last months. "We keep it" is not a reason.
         */
        'retention_days' => (int) env('SUPPORT_CONVERSATION_RETENTION_DAYS', 90),

        /*
         * The most reads of the stored conversations by one user in one hour: the list, a transcript, and a
         * deletion (ADR 0028). The reads cost no tokens. While a run is in progress, the chat page reads the
         * transcript every 2 seconds, and the worst run takes 100 seconds: 50 reads. So the limit is above the
         * limit of the questions, and two runs in one hour still fit.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_CONVERSATION_READS_PER_HOUR', 120),
    ],

    'cache' => [
        /*
         * The prompt cache of the history of a conversation (SupportAgent::providerOptions(), ADR 0025). On: each
         * request to Anthropic has a cache marker on its last message, so the next step of the turn reads the
         * whole request of this step from the cache, and pays the input price only for what it adds. The
         * instructions and the tool definitions have their own markers in each case (the attributes of
         * SupportAgent).
         *
         * On. Measured on the script omar-long with claude-sonnet-5-5: with the two attributes only, a cache rate
         * of 54.3% and $0.4772 for the 25 turns; with this marker too, 76.7% and $0.3569. The marker helps inside a
         * turn: step 2 reads step 1. The first step of a turn reads only the instructions and the tool definitions
         * when compaction changed the start of the history, and that was the case in 20 of 24 turns.
         */
        'history' => (bool) env('SUPPORT_CACHE_HISTORY', true),
    ],

    'tools' => [
        /*
         * Deferred tool loading for the tools of a draft answer that only an admin reads (ToolSet, ADR 0020):
         * LookupRefunds and ListSupportRequests are in one ToolSearch, and the model loads a definition when it
         * searches for it.
         *
         * Off. Measured with claude-sonnet-5-5 on the draft set of support:draft-set (8 support requests):
         * - By a real count, the two definitions are 325 tokens, and the search tool in their place is 385. So a
         *   step without a search costs 60 tokens more, not fewer.
         * - Off: 92,458 input tokens, and 7 of 8 drafts called a tool of an admin. On: 97,785 input tokens (+5.8%),
         *   and 1 of 8 searched. The drafts were faster with it on (26.6 s, not 44.0 s) because they read less.
         * - A draft that searched took 3 steps in place of 2: support request 19 took 19,888 input tokens, not 12,602.
         * Deferred loading pays when the definitions are large and most runs need few of them. Measure again with
         * support:draft-set when a tool set grows.
         */
        'deferred_loading' => (bool) env('SUPPORT_DEFERRED_TOOL_LOADING', false),
    ],

    'articles' => [
        /*
         * How the assistant gets the help articles of a message (RetrievalMode, ADR 0046): `block` (code searches before
         * the prompt, for each message), `tool` (the model searches when it decides to), or `block_and_tool`. The mode
         * selects the block, the search tool, and the lines of the instructions together.
         *
         * Measured on 2026-12-25 with the 39 cases of the eval answers, one run of each mode (runs 157 to 159). `source`:
         * 17 of 21 with `block`, 20 with `tool`, and 21 with `block_and_tool`. Cost of one question with an equal prompt
         * cache: $0.0062, $0.0071, and $0.0067. Median time to the first text: 0.8, 3.6, and 1.3 seconds. The default is
         * the cheapest mode that loses no source. Measure again when the model, the search, or the questions change.
         */
        'mode' => env('SUPPORT_ARTICLE_MODE', 'block_and_tool'),

        'search' => [
            /*
             * Which searches run for a question when the embedding provider works (ChunkSearchMode, ADR 0051): `vector`,
             * `hybrid_all` (the vector search and the keyword search for each question), or `hybrid_exact` (the keyword
             * search only for a question with an exact term). RankFusion merges the two lists.
             *
             * Measured on 2026-12-27 with the question set (127 questions, runs 179 to 181). The passage is first for 45 of 61
             * questions of the groups answered and long with `vector`, 38 with `hybrid_all`, and 45 with `hybrid_exact`.
             * Mean reciprocal rank: 0.833, 0.744, and 0.833. For the group exact: 0.958, 0.944, and 0.938. So no merge has
             * a gain, and the default is `vector`. The code stays for an application with codes that have no meaning.
             * Measure again when an article gets such a code, or when the count of the articles grows much.
             */
            'mode' => env('SUPPORT_ARTICLE_SEARCH_MODE', 'vector'),

            /*
             * The merge of a hybrid mode. Each search gives `candidates` chunks to it. Two lists of 20 are 40 different
             * chunks at most, which is `max_chunks`. `keyword_weight` is the vote of the keyword list. The vote of the
             * vector list is 1.
             */
            'hybrid' => [
                'candidates' => (int) env('SUPPORT_ARTICLE_SEARCH_HYBRID_CANDIDATES', 20),
                'keyword_weight' => (float) env('SUPPORT_ARTICLE_SEARCH_KEYWORD_WEIGHT', 1.0),
            ],

            /*
             * The lowest similarity of a chunk of a help article that a search returns (ADR 0033 and ADR 0037). Below
             * it, the search returns no article, and the client shows the way to send a support request.
             *
             * Measured on 2026-12-22 with voyage-4, 1,024 dimensions, and the 36 articles: the first result of 18
             * probe questions (support:articles:search --min=0). The questions that an article answers: 0.396 to
             * 0.654. The questions that are not about Oktopus: 0.100 to 0.213. 0.30 is the middle of the space
             * between the two groups. The questions about Oktopus that no article answers: 0.186 to 0.458, so 4 of 5
             * still get a near article that does not answer them. No minimum separates them. Measure again when the
             * model, the dimensions, or the articles change.
             *
             * Measured again on 2026-12-23 with the question set, version 1 (66 questions, support:articles:measure,
             * limit 3): hit at 1 / hit at k 83.3% / 97.0% at 0.20, 81.8% / 95.5% at 0.30, 77.3% / 89.4% at 0.40. 0.40
             * loses 4 questions, so it is too high. 0.20 gains 1 question ("How can I talk to a real person?", 0.259),
             * and the questions that are not about Oktopus reach 0.213. The value stays 0.30 until the set has these
             * questions (Module 11, Lesson 4).
             *
             * Measured again on 2026-12-23 with the groups long, none, and off of the question set (94 questions,
             * support:articles:measure --group, limit 3). A question that is not about Oktopus reaches 0.327, and a
             * question about Oktopus that no article answers reaches 0.499. An empty block for each question of the
             * group none needs 0.50. Then the hit at k of the group answered falls from 95.5% to 72.7%, and the hit at
             * k of the group long from 100.0% to 28.6%. No minimum separates the groups, so the value stays 0.30
             * (ADR 0036). Module 13 gives the decision "this article answers the question" to the model.
             *
             * Measured again on 2026-12-25 with the chunks of Module 12 and 15 questions of the group none (101
             * questions, limit 4). At 0.35, 6 of the 15 questions get an empty block. An empty block for 14 of the
             * 15 needs 0.50, and the hit at k of the group answered then falls from 98.5% to 77.9%. So the model
             * that answers makes the decision, and a refusal has a form and a marker that code reads (ADR 0041).
             *
             * Measured again on 2026-12-24 with chunks of 1,000 characters (ADR 0037, 94 questions, limit 5 chunks).
             * The similarity is now the similarity of a chunk, and the chunk that answers a question is nearer to
             * it than its whole article was. Hit at 1 / hit at k of the questions that an article answers (80): 88.8%
             * / 98.8% at 0.30 and at 0.35, 83.8% / 92.5% at 0.40. Empty blocks of the groups none and off (14): 7 at
             * 0.30, 9 at 0.35, 11 at 0.40. 0.35 loses no question, it gains 2 empty blocks, and the mean block falls
             * from 1,480 to 1,328 estimated tokens. 0.40 loses 5 questions. So the value is 0.35. Measure again when
             * the chunker or its settings change.
             *
             * Measured again on 2026-12-24 with the context header and chunks of 120 to 400 tokens (ADR 0039, 95
             * questions). 0.35 and 0.40 give the same three hit rates, and 0.40 gives one more empty block (10 of 14
             * against 9). 0.42 loses 4 questions at k. One question is not a result, and 0.40 is next to the loss, so
             * the value stays 0.35.
             */
            'min_similarity' => (float) env('SUPPORT_ARTICLE_SEARCH_MIN_SIMILARITY', 0.35),

            /*
             * The articles of one search when the client gives no limit, and the most that it can ask for. A
             * page for a person shows a few results. The number for the model is `context.limit` below.
             */
            'default_limit' => 5,
            'max_limit' => 10,

            /*
             * The most chunks that one search reads from the index (SearchHelpArticleChunks, ADR 0037). A search
             * of articles reads `chunks_for_one_article` chunks for each article of its limit, and keeps the best
             * chunk of each article. So a long article with many near chunks cannot fill the page alone. 40 is 4
             * chunks for each of the 10 articles of the largest page.
             *
             * 40 is also the default of `hnsw.ef_search`, the candidates that pgvector keeps in one scan of the HNSW
             * index. Read the plan of the query and that setting before you make this value larger.
             */
            'chunks_for_one_article' => 4,
            'max_chunks' => 40,

            /*
             * The characters of a question. A search question is a sentence, not a document. The questions of the
             * probe had 4 to 13 tokens. 300 characters have 1,300 tokens at most, by the bound of EmbeddingLimits.
             */
            'min_question_length' => 3,
            'max_question_length' => 300,

            /*
             * The most searches of one user in one hour, in the three apps together. A search is one request to
             * the embedding model, and a repeated question is free (the cache of the query vectors). So the limit
             * is three times the limit of the questions to the assistant, and it has no daily token budget.
             */
            'rate_limit_per_hour' => (int) env('SUPPORT_ARTICLE_SEARCHES_PER_HOUR', 60),
        ],

        /*
         * The reranker: the second stage of the search (SearchHelpArticleChunks, ADR 0052). The model is in config/ai.php
         * (providers.voyageai.models.reranking).
         */
        'rerank' => [
            /*
             * Measured on 2026-12-27 with rerank-3 and the 61 questions with a passage of the groups answered and long. The
             * passage is first for 51 questions, against 45, and in the first 4 chunks for 61, against 58. Mean reciprocal
             * rank: 0.911, against 0.833. rerank-3-lite: 50, 60, and 0.895. The eval answers (39 cases, runs 170 and 186):
             * the same scores, and $0.223 against $0.261 with an equal prompt cache, because the block has 4 chunks and not
             * 8. The reranker adds a median of 0.6 seconds before the first text.
             */
            'enabled' => (bool) env('SUPPORT_ARTICLE_RERANK', true),

            /*
             * The chunks that the first stage gives to the reranker, with no minimum similarity. The reranker cannot find a
             * chunk that is not here. Measured on 2026-12-27: 10 and 20 give the same passages. The value is 20, because the
             * chunk of the case walid-last-trip-money is at position 14 of the first stage. A question costs 2,701 tokens on
             * average with 20: $0.000135.
             */
            'candidates' => (int) env('SUPPORT_ARTICLE_RERANK_CANDIDATES', 20),

            /*
             * The lowest score of a chunk that the search returns. It replaces the minimum similarity when the reranker
             * worked. A score belongs to one model: measure again when the model or the articles change.
             *
             * Measured on 2026-12-27 with rerank-3 (127 questions). 0.50 is the highest tested value that loses no passage of
             * the groups answered and long. 0.55 loses 2. The lowest score of a passage there is 0.538, so the space is small,
             * and the value comes from the questions that measure it. Empty blocks for the 20 questions of the groups none
             * and off: 6 at 0.40, 13 at 0.45, 17 at 0.50. The minimum similarity gave 10.
             */
            'min_score' => (float) env('SUPPORT_ARTICLE_RERANK_MIN_SCORE', 0.50),

            /*
             * The most seconds of one attempt. The user waits for it before the first text of each answer, and the search
             * has a complete result without it. Measured on 2026-12-27, 127 requests one after the other: a median of 606
             * ms, 976 ms at the 95th percentile, and 1,209 ms at most.
             */
            'timeout' => (int) env('SUPPORT_ARTICLE_RERANK_TIMEOUT', 3),
        ],

        /*
         * The sub-question step (DivideQuestion, ADR 0053): a small model divides a message with two parts or three, and
         * code makes one search for each part. It is off: one line in the instructions of the tool gave as many complete answers
         * (22 of 24, against 23 of 24). The step saved 14% of the cost of a message whose block missed a part, and it added a
         * median of 0.8 seconds to each message, also to a message with one subject.
         *
         * Measured again on 2026-12-29 with the condition below (ADR 0056, runs 291 to 296). It is still off. For the 6 messages
         * whose block misses a part, 17 of 18 answers are complete with the step and without it, and one answer costs $0.0090
         * against $0.0107. 16 other messages of the eval answers have a sign, and their block is already complete. They wait for
         * the small model and for one more reranking request, and they gain nothing. Turn the step on with the retrieval mode
         * `block`: the assistant then has no search tool.
         */
        'sub_questions' => [
            'enabled' => (bool) env('SUPPORT_ARTICLE_SUB_QUESTIONS', false),

            /*
             * True: only a message with a sign of two parts goes to the small model (PartSigns, ADR 0056). False: each message
             * goes to it.
             *
             * Measured on 2026-12-29 with the question set: 12 of the 14 messages with two parts have a sign, and 7 of the 149
             * other questions. The two messages with no sign have their two parts in the block of one search. The search has the
             * same scores with the condition and without it: hit_parts for 21 of 22 messages, against 16 with the step off.
             */
            'only_with_signs' => (bool) env('SUPPORT_ARTICLE_SUB_QUESTIONS_ONLY_WITH_SIGNS', true),

            /*
             * The model that divides the message (SubQuestionAgent). The user waits for it before the first text: 159 requests
             * on 2026-12-28 had a median of 823 ms and 1,070 ms at most, and one costs approximately $0.0001.
             */
            'model' => env('SUPPORT_ARTICLE_SUB_QUESTIONS_MODEL', 'claude-haiku-5-5'),

            /*
             * The most chunks of the block of a divided message. A message with one part has `context.limit`. The maximum of
             * tokens of the block, `context.max_tokens`, does not change. With 4 and with 6 chunks, the block had each part for
             * 13 of 14 messages, and 4 chunks have 25% fewer tokens (841 against 1,119).
             */
            'limit' => (int) env('SUPPORT_ARTICLE_SUB_QUESTIONS_LIMIT', 4),
        ],

        /*
         * HyDE (WriteHypotheticalAnswer, ADR 0054): a small model writes a hypothetical answer to the message, and the first
         * stage of the search uses its vector. The mode (HydeMode) is `off`, `replace` (the vector of the hypothetical answer
         * only), or `add` (the two vectors, merged with RankFusion).
         *
         * Measured on 2026-12-28 with the question set. The block has the passage for 61 of 61 questions of the groups answered
         * and long with `off`, 60 with `replace`, and 61 with `add`. For the group short, it has an accepted article for 7 of 10
         * messages with each mode. The 20 candidates already have the passage for 61 of 61 questions, so HyDE has nothing to
         * correct. Measure again when hit_candidates of ai:eval retrieval falls for the groups answered or long.
         */
        'hyde' => [
            'mode' => env('SUPPORT_ARTICLE_HYDE_MODE', 'off'),

            /*
             * The model that writes the hypothetical answer (HypotheticalAnswerAgent). The user waits for it before the first
             * text: 358 requests on 2026-12-28 had a median of 1,279 ms and 1,881 ms at most, and one costs approximately
             * $0.0001.
             */
            'model' => env('SUPPORT_ARTICLE_HYDE_MODEL', 'claude-haiku-5-5'),
        ],

        /*
         * The chunks of the help articles (IngestHelpArticle, ADR 0037).
         */
        'chunks' => [
            /*
             * The most estimated tokens of one chunk (MarkdownChunker, ADR 0038), in the unit of `context.max_tokens`
             * below. After a change of this value or of the next one, run support:articles:ingest: until then,
             * the search reads the chunks of the old value (ADR 0040).
             *
             * Measured on 2026-12-24 with the question set (95 questions, 62 with a passage, minimum similarity 0.35,
             * limit 5, support:articles:measure --chunk-max --chunk-min). 150 cuts 4 passages apart: hit at the passage
             * 55 of 62, against 59 at 250, 400, and 600. 250 divides two tables or lists of the articles. 600 gives
             * almost the chunks of 400. So the value stays 400.
             */
            'max_tokens' => (int) env('SUPPORT_ARTICLE_CHUNK_MAX_TOKENS', 400),

            /*
             * A chunk with fewer estimated tokens joins the chunk next to it, when the two fit the maximum (ADR 0039).
             * 0: no chunk joins another.
             *
             * Measured on 2026-12-24 with the maximum 400, in the same table. Hit at 1 of 81: 63 at 0, 64 at 40, 66 at
             * 80, 69 at 120, 67 at 160, 68 at 200. Mean block: 599, 623, 776, 919, 1,061, and 1,115 estimated tokens.
             * 160 gains 2 passages and loses 2 first places, for 15% more tokens. One or two questions are below what
             * the set can show, so the value is the smaller one, 120.
             */
            'min_tokens' => (int) env('SUPPORT_ARTICLE_CHUNK_MIN_TOKENS', 120),

            /*
             * The most ingestion jobs that start in one minute (IngestHelpArticleJob). Each job is one request to
             * the embedding provider for a help article of Oktopus. Read on 2026-12-23 in the documentation of
             * VoyageAI: an account with a payment method has 2,000 requests and 8 million tokens in one minute for
             * voyage-4, and a request above the limit gets a 429. The searches of the users share that limit. So
             * the ingestion takes 300 at most, and a large import cannot make the search of a user fail.
             */
            'requests_per_minute' => (int) env('SUPPORT_ARTICLE_INGESTIONS_PER_MINUTE', 300),

            /*
             * The most minutes that the search may answer from the old chunks of a changed article (ADR 0040). Above
             * it, support:articles:status fails and writes a warning. The four tries of a job and their delays take
             * 12.5 minutes, so 30 minutes is a job that failed or a queue that does not run.
             */
            'max_stale_minutes' => 30,
        ],

        /*
         * The help articles in the prompt of a question and of a draft answer (RetrieveHelpArticles, ADR 0034).
         */
        'context' => [
            /*
             * The most chunks of one prompt. Each chunk in a prompt costs tokens in each step of the turn. 0 turns
             * the retrieval off: no request to the embedding provider, and no block in the prompt.
             *
             * The value was 3 whole articles until the articles were divided into chunks (ADR 0037). Measured on
             * 2026-12-23 with the question set, version 1, and whole articles: hit at k 81.8% with 1, 95.5% with 3,
             * 97.0% with 4 and with 5. 5 chunks of 1,000 characters are a start value: approximately the text of
             * one long article, from the best parts of several.
             *
             * Measured on 2026-12-24 with chunks of 120 to 400 tokens (ADR 0039, 95 questions, 62 with a passage). Hit
             * at k is 80 of 81 for each limit from 3 to 8. Hit at the passage: 58 at 3, 59 at 4, 5, and 6, 60 at 8. Mean
             * block: 596, 764, 919, 1,074, and 1,355 estimated tokens. 4 loses no question against 5, so it is 4.
             *
             * Measured on 2026-12-25 with the answers of the model (ADR 0043, the 36 cases of the groups answered, long,
             * data, unseen, and none of the eval answers, one run of each limit). `source`: 18 of 21 at 2, 19 at 4, 20
             * at 8, and 21 at 15. `refuses`: 34 of 36 at 2, and 35 of 36 at 4, 8, and 15. Cost with an equal prompt
             * cache: $0.213, $0.239, $0.250, and $0.299. With 2, one question that an article answers got a refusal,
             * and the model searched 7 times against 5.
             *
             * 8 since 2026-12-25. 4 had two known losses. The article of the case fadi-did-not-cancel is at rank 7, so
             * a block of 4 does not have it, and the model must search. That block holds a near article, and the model
             * searched in 0 of 9 runs. With 8 and 15, the block has the article, and the case passed 5 of 5. 8 costs 5%
             * more for each question. 8 has one known loss: the case walid-last-trip-money needs a search or 15
             * chunks, and the model searched in 0 of 2 runs with 8. Measure again when the rank is better (Module 15).
             *
             * 4 since 2026-12-27, with the reranker (ADR 0052, 61 questions with a passage). The passage is in the block for
             * 60 questions with 3, and for 61 with 4, 5, and 8. The eval answers, 39 cases: `source` 21 of 21 with 4 and
             * with 8, `refuses` 38 of 39 with the two, and $0.223 against $0.244 with an equal prompt cache. The article of
             * fadi-did-not-cancel is now at rank 3, and the article of walid-last-trip-money at rank 2. When you turn the
             * reranker off, set 8.
             *
             * 5 since 2026-12-28 (ADR 0055). The answer to around-application-sent needs two chunks of one article, and the
             * second one is at rank 5. With 4, 0 of 4 answers had its text, and with 5, 3 of 3. The mean block of the question
             * set has 893 estimated tokens, against 778. The 39 cases have the same scores of `source` and `refuses`.
             */
            'limit' => (int) env('SUPPORT_ARTICLE_CONTEXT_LIMIT', 5),

            /*
             * The most estimated tokens of the chunks of one prompt (ContextEstimate). A chunk that does not fit
             * is left out whole. The value comes from the time of whole articles: by the estimate, the median article that a rider or a driver can read has
             * approximately 430 tokens in the block, and the longest has 1,565. So 2,500 holds three median articles,
             * or the longest article and two median ones.
             *
             * Measured on 2026-12-23 with the question set, version 1 (minimum 0.30, limit 3): 3 of 66 blocks left an
             * article out, and 3,500 gave the same hit rate (95.5%). With the limit 4, 3,500 gained one question: the
             * long article apply-to-drive. A larger block for each question to fit one long article is the problem of
             * Module 12 (chunks), so the value stays 2,500.
             *
             * On 2026-12-24, with 4 chunks of 400 tokens at most, the largest block of the question set has 1,286 tokens,
             * so each chunk fits. The value is now a guard against a chunk that the chunker cannot divide.
             *
             * On 2026-12-25, with 8 chunks (ADR 0043), the largest block of the 110 questions of the two question sets
             * has 2,246 tokens, and the mean block has 1,291. So each block still fits. The budget of a turn is
             * `turn.max_tokens`, and the block must leave room for a search: a test holds that this value is smaller.
             * The value is also the maximum of one search result.
             */
            'max_tokens' => (int) env('SUPPORT_ARTICLE_CONTEXT_MAX_TOKENS', 2500),

            /*
             * The order of the chunks in the block and in a search result (ChunkOrder): `article` (the chunks of one
             * article together, in the sequence of the article), `best_first`, or `best_last`.
             *
             * Measured on 2026-12-25 with the same 36 cases, one run of each order at the limits 4 and 15 (ADR 0043).
             * `source`: 19, 20, and 20 of 21 at 4, and 21 of 21 for each order at 15. Each failure is a case with no
             * search (fadi-did-not-cancel, walid-last-trip-money), which is a decision of the model. `answer_has`: 15 of 15 in each run.
             * So the order shows no effect that these runs can prove. `article` stays: the text of an article is
             * readable, and its tags are there one time.
             */
            'order' => env('SUPPORT_ARTICLE_CONTEXT_ORDER', 'article'),
        ],

        /*
         * Parent text (AddParentText, ADR 0055): the text around the best chunk of the block. The mode (ParentTextMode) is
         * `none`, `neighbours`, or `article`. It uses the room that is left below `context.max_tokens`.
         *
         * Measured on 2026-12-28 with a block of 4 chunks. The group around has its two chunks in the block for 7 of 8 questions
         * with `none`, and for 8 with `neighbours` and with `article`. The mean block has 778, 908, and 1,043 estimated tokens. A
         * block of 5 chunks with `none` has 8 of 8 too, and 893 tokens, so the mode is `none`. Measure again when an article gets
         * many more sections, or when hit_parts of the group around falls.
         */
        'parent' => [
            'mode' => env('SUPPORT_ARTICLE_PARENT_MODE', 'none'),
        ],

        /*
         * The budget of the help articles of one turn (TurnChunks, ADR 0043): the block and each search result
         * together. A chunk that the turn already has is not sent again, and it does not count two times.
         */
        'turn' => [
            /*
             * The most chunks of one turn. With the block of 8, it was a full block and one full search result (4). With the
             * block of 4 or 5 (ADR 0052, ADR 0055), a second search has room too. Measured on 2026-12-25 (run 111, a block of 8): the
             * largest turn has 8 chunks, and no turn of the eval answers searched two times. A second search gets the room
             * that is left.
             */
            'max_chunks' => (int) env('SUPPORT_ARTICLE_TURN_MAX_CHUNKS', 12),

            /*
             * The most estimated tokens of the chunks of one turn: the largest block of the question sets (2,246) and
             * a search result of the eval answers (740 to 1,019). Measured on 2026-12-25 (run 111): the largest turn
             * has 2,214 tokens. The context limit of a conversation holds this maximum: change the two values
             * together (`conversations.context_limit`).
             */
            'max_tokens' => (int) env('SUPPORT_ARTICLE_TURN_MAX_TOKENS', 3500),
        ],

        /*
         * The search tool of the assistant (FindHelpArticles, ADR 0042): the model searches the help articles with
         * its own query. `mode` above says if the assistant has it.
         */
        'tool' => [
            /*
             * The most chunks of one result. Each chunk of a tool result costs tokens in each later step of the
             * turn. 4 was the limit of the block (`context.limit`) until 2026-12-28, and the question set measured it. The
             * default of the SDK tool is 15. A result also has the maximum of tokens of the block (`context.max_tokens`), and
             * the block and the results share the budget of the turn (`turn`).
             */
            'limit' => (int) env('SUPPORT_ARTICLE_TOOL_LIMIT', 4),

            /*
             * The most searches of one run. A run has 5 steps (SupportAgent::MaxSteps): two calls of the data tools,
             * two searches, and the answer. The next search makes no request, and its result tells the model to
             * answer. Without this maximum, a model that searches again and again uses each step.
             */
            'max_searches' => (int) env('SUPPORT_ARTICLE_TOOL_MAX_SEARCHES', 2),
        ],
    ],

    'requests' => [
        /*
         * The most support requests one user may send in one hour, from the user app and the driver app
         * together. Each new support request gets a triage, so this is a limit of cost also.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_REQUESTS_PER_HOUR', 10),
    ],

    'drafts' => [
        /*
         * The most draft answers one admin may ask for in one hour.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_DRAFTS_PER_HOUR', 60),

        /*
         * The model that writes the draft answers. Empty: the default model of config/ai.php.
         *
         * Production uses claude-sonnet-5-5. On the draft set, claude-haiku-5-5 cost 20 times less and was
         * faster, but it gave safety advice in each draft answer to a safety report, and the instructions
         * forbid that. Run support:draft-set with the two models again before you change this value.
         */
        'model' => env('SUPPORT_DRAFTS_MODEL') ?: null,
    ],

    'triage' => [
        /*
         * The most triages one admin may ask for in one hour, through the API. The command support:triage
         * does not use this limit.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_TRIAGES_PER_HOUR', 60),

        /*
         * The model that writes the triage of a support request. Empty: the default model of config/ai.php.
         *
         * Production uses claude-sonnet-5-5. On the triage eval (ai:eval triage), it passed 38 of 38 cases in
         * four runs. claude-haiku-5-5 cost 17 times less, but it passed 37 of 38: it gave a cancellation fee
         * that a driver caused the priority normal, and an admin reads it after the payment problems of the
         * day. claude-opus-5-5 cost two times more and passed 37 of 38 also. Run ai:eval triage with the two
         * models again, and read the stored runs with ai:eval:runs triage, before you change this value.
         */
        'model' => env('SUPPORT_TRIAGE_MODEL') ?: null,
    ],
];
