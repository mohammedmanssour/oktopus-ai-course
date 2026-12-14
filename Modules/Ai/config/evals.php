<?php

return [
    /*
     * The most one run of an eval may cost, in USD. The runner of ai:eval adds the cost of each case and stops
     * before the next request when the sum reaches this value. The option --max-cost changes it for one run.
     *
     * One dollar is four runs of the triage eval with the default model, or two with the bigger model. A run
     * that needs more is a run that a person reads first.
     */
    'max_cost_per_run_usd' => 1.00,

    /*
     * The tokens of one case that the cost estimate of ai:eval uses when the eval has no completed run yet.
     * After the first run, the estimate uses the mean tokens of the last completed run of the eval.
     */
    'first_run_tokens' => [
        'input' => 2500,
        'output' => 200,
    ],
];
