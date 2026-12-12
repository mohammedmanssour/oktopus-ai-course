<?php

namespace Modules\Support\Agents\Concerns;

/**
 * The instructions of an agent come from a file of the Support module, and they have a version.
 *
 * The instructions are a file, so a change of them is a change in version control with its own review.
 * The agent names its file in the constant `InstructionsPath`, as a path from the root of the module.
 */
trait ReadsInstructionsFile
{
    public function instructions(): string
    {
        return trim((string) file_get_contents(module_path('Support', self::InstructionsPath)));
    }

    /**
     * The first eight characters of the hash of the instructions. It changes when one character of them changes.
     */
    public function instructionsVersion(): string
    {
        return substr(hash('sha256', $this->instructions()), 0, 8);
    }
}
