<?php

namespace Modules\Support\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * The Support module holds the AI features of Oktopus (docs/adr/0011-ai-code-in-its-own-modules-behind-the-laravel-ai-sdk.md).
 * It has no routes and no tables yet: its one Action is called from code.
 */
class SupportServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Support';
}
