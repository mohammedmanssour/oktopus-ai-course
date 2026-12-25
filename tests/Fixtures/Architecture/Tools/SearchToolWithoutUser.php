<?php

namespace Tests\Fixtures\Architecture\Tools;

use Laravel\Ai\Tools\SimilaritySearch;

/**
 * A tool that extends a tool of the SDK. The file does not name the Tool contract, and the architecture tests must
 * find it. It has no user, no channel, and no maximum of its result, so each test must name it.
 */
class SearchToolWithoutUser extends SimilaritySearch
{
    public function __construct()
    {
        parent::__construct(using: fn (string $query): array => []);
    }
}
