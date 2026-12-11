<?php

return [
    'questions' => [
        /*
         * The most questions one user may send in one hour.
         */
        'rate_limit_per_hour' => (int) env('SUPPORT_QUESTIONS_PER_HOUR', 20),
    ],
];
