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

    'drafts' => [
        /*
         * The most draft answers one admin may ask for in one hour.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_DRAFTS_PER_HOUR', 60),
    ],
];
