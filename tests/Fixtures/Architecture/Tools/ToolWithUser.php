<?php

namespace Tests\Fixtures\Architecture\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Users\Models\User;

/**
 * Obeys the "each tool starts at the user" rule: the user is a parameter of its constructor. Obeys the "each tool
 * names the most characters of its result" rule too.
 */
final class ToolWithUser implements Tool
{
    public const int MaxResultCharacters = 100;

    public function __construct(private readonly User $user) {}

    public function description(): string
    {
        return 'Reads data of the user.';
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
        return (string) $this->user->id;
    }
}
