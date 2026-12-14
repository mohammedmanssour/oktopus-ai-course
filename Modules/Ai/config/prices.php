<?php

/*
 * The prices of the AI provider for the models that Oktopus uses: USD for one million input tokens and for one
 * million output tokens, and the date the price list was read. Prices change: read the price list of the AI
 * provider before each release, and change the date with the price.
 *
 * A model that is not in this table has no price, not a price of zero. An eval refuses to run with it
 * (Modules\Ai\Support\Pricing).
 */
return [
    'models' => [
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'read_on' => '2026-12-14'],
        'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'read_on' => '2026-12-14'],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'read_on' => '2026-12-14'],
    ],
];
