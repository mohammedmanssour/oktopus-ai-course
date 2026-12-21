<?php

return [
    /*
     * Records each step of each agent in `context_steps`: the tokens, the time, the tools, and the size of each
     * part of the context (InspectContext, ADR 0018). Turn it off only to measure the inspector itself.
     */
    'enabled' => (bool) env('AI_INSPECTOR_ENABLED', true),

    /*
     * The days that a row of `context_steps` stays. The scheduler runs model:prune each day. Fourteen days keep
     * two weeks of comparison: a change and the week before it.
     */
    'keep_days' => (int) env('AI_INSPECTOR_KEEP_DAYS', 14),

    /*
     * The characters of one token, for the estimate of the input tokens of a step before the request
     * (ContextEstimate, ADR 0022). One ratio for text: the instructions, the tool definitions, and the messages.
     * One ratio for tool results: a table of ids, dates, and amounts has more tokens for each character.
     *
     * Measured with claude-sonnet-5-5 on the 43 steps of the conversation script omar-long, in English: the two
     * ratios that gave the smallest error against the real input tokens of each step. With them, the estimate was
     * between 4.3% below and 3.0% above the real count. Measure again for a different model, and for a different
     * language: an Arabic text has more tokens for each character.
     *
     * The conversation summary has its own ratio. Measured again at the end of Module 8, on 293 steps of six
     * conversations with compaction, the notes, and the prompt cache (omar-long three times, hassan-short,
     * yusuf-refund-claim, and omar-60): with the summary as text, the estimate was up to 12.2% below the real count. The block
     * of a summary has ids, dates, amounts, and the JSON of the pointers, so it has more tokens for each character
     * than the instructions. With 2.0 for the summary, the estimate was between 6.9% below and 7.4% above.
     */
    'characters_per_token' => [
        'text' => 2.7,
        'tool_results' => 1.6,
        'conversation_summary' => 2.0,
    ],

    /*
     * The share that ContextEstimate adds to its estimate. Ten percent is above the largest error below the real
     * count that was measured on the 293 steps (6.9%), so the estimate of each measured step is above its real
     * count: by 2.4% to 18.1%. The largest errors below the real count were in the three turns after a step with 15
     * tool calls: the estimate does not count the id and the structure of a tool call. The first margin was 5%,
     * from 43 steps without compaction (4.3% below at most). On a new run of omar-60 with these values (eval run
     * 56), the estimate was 2.6% to 16.1% above the real count in each of 122 steps.
     */
    'estimate_margin' => 0.10,
];
