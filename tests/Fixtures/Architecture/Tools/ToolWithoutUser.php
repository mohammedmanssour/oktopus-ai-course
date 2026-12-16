<?php

namespace Tests\Fixtures\Architecture\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * Breaks the "each tool starts at the user" rule on purpose: it has no constructor, so no user.
 */
final class ToolWithoutUser implements Tool
{
    public function description(): string
    {
        return 'Reads data of no user in particular.';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        return '';
    }
}
