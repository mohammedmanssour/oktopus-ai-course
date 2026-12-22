<?php

namespace Modules\Support\Data;

use MohammedManssour\DTO\Concerns\AsDTO;

/**
 * The result of one import of the help article files: the slugs of the articles in each group.
 */
class ImportedHelpArticlesData
{
    use AsDTO;

    /** @var list<string> the files that had no row */
    public array $created = [];

    /** @var list<string> the rows whose title, audience, or body changed */
    public array $changed = [];

    /** @var list<string> the rows that did not change */
    public array $unchanged = [];

    /** @var list<string> the rows that had no file */
    public array $deleted = [];

    public function files(): int
    {
        return count($this->created) + count($this->changed) + count($this->unchanged);
    }
}
