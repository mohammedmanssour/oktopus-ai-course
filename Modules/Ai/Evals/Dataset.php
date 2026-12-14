<?php

namespace Modules\Ai\Evals;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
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
     * @param  Collection<int, EvalCase>  $cases
     */
    private function __construct(
        public readonly string $version,
        public readonly Collection $cases,
    ) {}

    /**
     * The rules of the file. `input` and `expected` use `present`, because an empty object is a valid value.
     *
     * @var array<string, list<string>>
     */
    private const array Rules = [
        'cases' => ['required', 'array', 'list'],
        'cases.*' => ['array'],
        'cases.*.id' => ['required', 'string', 'distinct'],
        'cases.*.source' => ['required', 'string'],
        'cases.*.input' => ['present', 'array'],
        'cases.*.expected' => ['present', 'array'],
        'cases.*.note' => ['sometimes', 'string'],
    ];

    /**
     * @throws DatasetNotValidException when the file is missing, is not JSON, or has a case that is not valid
     */
    public static function fromFile(string $path): self
    {
        if (File::missing($path)) {
            throw new DatasetNotValidException("The dataset file {$path} does not exist.");
        }

        // File::json() gives null for a file that is not JSON, and the rule of `cases` refuses it.
        $data = Arr::wrap(File::json($path));

        $validator = Validator::make($data, self::Rules, ['cases.required' => 'The file is not JSON, or it has no case.']);

        if ($validator->fails()) {
            throw new DatasetNotValidException("The dataset file {$path} is not valid: ".implode(' ', $validator->errors()->all()));
        }

        return new self(
            substr(hash('sha256', File::get($path)), 0, 8),
            Collection::make(Arr::array($data, 'cases'))->map(
                fn (array $case): EvalCase => new EvalCase($case['id'], $case['source'], $case['input'], $case['expected'], $case['note'] ?? null),
            )->values(),
        );
    }

    public function count(): int
    {
        return $this->cases->count();
    }
}
