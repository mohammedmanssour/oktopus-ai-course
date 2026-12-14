<?php

namespace Tests\Unit\Architecture;

use Laravel\Ai\Contracts\Agent;

/**
 * Lists the agent classes an architecture test checks: each class in a directory that implements Agent.
 */
trait FindsAgents
{
    use ScansPhpFiles;

    /**
     * @return iterable<class-string<Agent>>
     */
    private function agentsIn(string $directory): iterable
    {
        foreach ($this->phpFiles($directory) as $path) {
            $class = $this->classIn($path);

            if ($class !== null && is_subclass_of($class, Agent::class)) {
                yield $class;
            }
        }
    }

    /**
     * The name of the class a file declares, when the file names the Agent contract. Other files are not loaded.
     *
     * @return class-string|null
     */
    private function classIn(string $path): ?string
    {
        $code = (string) file_get_contents($path);

        if (! str_contains($code, Agent::class)
            || preg_match('/^namespace\s+([^;]+);/m', $code, $namespace) !== 1
            || preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $code, $class) !== 1) {
            return null;
        }

        $name = $namespace[1].'\\'.$class[1];

        return class_exists($name) ? $name : null;
    }
}
