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
         */
        'daily_token_budget' => (int) env('SUPPORT_DAILY_TOKEN_BUDGET', 60000),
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
