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
];
