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
     */
    'characters_per_token' => [
        'text' => 2.7,
        'tool_results' => 1.6,
    ],

    /*
     * The share that ContextEstimate adds to its estimate. Five percent is above the largest error below the real
     * count that was measured (4.3%), so the estimate of each measured step is at or above its real count.
     */
    'estimate_margin' => 0.05,
];
