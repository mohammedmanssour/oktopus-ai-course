<?php

namespace Modules\Ai\Evals;

use Modules\Ai\Exceptions\DatasetNotValidException;

/**
 * The cases of an eval, read from a JSON file in version control: `{"cases": [...]}`, where each case has an
 * `id`, a `source`, an `input`, an `expected`, and an optional `note`.
 *
 * The version is the first eight characters of the hash of the file. A change of one label changes it, so
 * two runs on two versions of the dataset do not compare, and the version says so.
 */
final class Dataset
{
    /**
     * @param  list<EvalCase>  $cases
     */
    private function __construct(
        public readonly string $version,
        public readonly array $cases,
    ) {}

    /**
     * @throws DatasetNotValidException when the file is missing, is not JSON, or has a case that is not valid
     */
    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new DatasetNotValidException("The dataset file {$path} does not exist.");
        }

        $json = (string) file_get_contents($path);
        $decoded = json_decode($json, true);

        if (! is_array($decoded) || ! is_array($decoded['cases'] ?? null) || ! array_is_list($decoded['cases'])) {
            throw new DatasetNotValidException("The dataset file {$path} is not a JSON object with a list of cases.");
        }

        $cases = [];
        $ids = [];

        foreach ($decoded['cases'] as $index => $case) {
            $cases[] = $evalCase = self::case($case, $index);

            if (isset($ids[$evalCase->id])) {
                throw new DatasetNotValidException("The id {$evalCase->id} is in the dataset two times.");
            }

            $ids[$evalCase->id] = true;
        }

        if ($cases === []) {
            throw new DatasetNotValidException("The dataset file {$path} has no case.");
        }

        return new self(substr(hash('sha256', $json), 0, 8), $cases);
    }

    public function count(): int
    {
        return count($this->cases);
    }

    private static function case(mixed $case, int $index): EvalCase
    {
        if (! is_array($case)) {
            throw new DatasetNotValidException("Case {$index} is not an object.");
        }

        foreach (['id', 'source', 'input', 'expected'] as $key) {
            if (! array_key_exists($key, $case)) {
                throw new DatasetNotValidException("Case {$index} has no {$key}.");
            }
        }

        if (! is_string($case['id']) || $case['id'] === '' || ! is_string($case['source']) || $case['source'] === '') {
            throw new DatasetNotValidException("Case {$index} has an id or a source that is not a string.");
        }

        if (! is_array($case['input']) || ! is_array($case['expected'])) {
            throw new DatasetNotValidException("The case {$case['id']} has an input or an expected that is not an object.");
        }

        if (array_key_exists('note', $case) && ! is_string($case['note'])) {
            throw new DatasetNotValidException("The case {$case['id']} has a note that is not a string.");
        }

        return new EvalCase($case['id'], $case['source'], $case['input'], $case['expected'], $case['note'] ?? null);
    }
}
