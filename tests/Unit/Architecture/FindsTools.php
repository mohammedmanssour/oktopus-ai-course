<?php

namespace Tests\Unit\Architecture;

use Laravel\Ai\Contracts\Tool;

/**
 * Lists the tool classes an architecture test checks: each class in a directory that implements Tool. A class that
 * extends a tool of the SDK, such as SimilaritySearch, implements Tool too.
 */
trait FindsTools
{
    use ScansPhpFiles;

    /**
     * @return iterable<class-string<Tool>>
     */
    private function toolsIn(string $directory): iterable
    {
        foreach ($this->phpFiles($directory) as $path) {
            $class = $this->toolClassIn($path);

            if ($class !== null && is_subclass_of($class, Tool::class)) {
                yield $class;
            }
        }
    }

    /**
     * The name of the class a file declares, when the file names the Tool contract or a tool of the SDK. Other files
     * are not loaded.
     *
     * @return class-string|null
     */
    private function toolClassIn(string $path): ?string
    {
        $code = (string) file_get_contents($path);

        if ((! str_contains($code, Tool::class) && ! str_contains($code, 'Laravel\\Ai\\Tools\\'))
            || preg_match('/^namespace\s+([^;]+);/m', $code, $namespace) !== 1
            || preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $code, $class) !== 1) {
            return null;
        }

        $name = $namespace[1].'\\'.$class[1];

        return class_exists($name) ? $name : null;
    }
}
