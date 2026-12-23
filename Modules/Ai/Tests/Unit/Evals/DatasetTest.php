<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\Dataset;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Exceptions\DatasetNotValidException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DatasetTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_reads_each_case_with_its_input_its_expected_values_and_its_note(): void
    {
        $dataset = Dataset::fromFile($this->file('{"cases": [
            {"id": "a", "source": "demo", "input": {"text": "Hello"}, "expected": {"category": "other", "amounts": []}, "note": "No question."},
            {"id": "b", "source": "edge", "input": {"text": "Help"}, "expected": {"category": "other"}}
        ]}'));

        $this->assertSame(2, $dataset->count());
        $this->assertSame('a', $dataset->cases[0]->id);
        $this->assertSame('demo', $dataset->cases[0]->source);
        $this->assertSame(['text' => 'Hello'], $dataset->cases[0]->input);
        $this->assertSame(['category' => 'other', 'amounts' => []], $dataset->cases[0]->expected);
        $this->assertSame('No question.', $dataset->cases[0]->note);
        $this->assertNull($dataset->cases[1]->note);
    }

    #[Test]
    public function a_case_has_an_expected_value_for_a_field_only_when_the_field_is_in_expected(): void
    {
        $case = Dataset::fromFile($this->file('{"cases": [{"id": "a", "source": "demo", "input": {}, "expected": {"category": "other", "amounts": []}}]}'))->cases[0];

        $this->assertTrue($case->hasExpectedValueFor('category'));
        $this->assertTrue($case->hasExpectedValueFor('amounts'));
        $this->assertFalse($case->hasExpectedValueFor('language'));
    }

    #[Test]
    public function the_version_is_eight_characters_of_the_hash_of_the_file_and_changes_with_one_label(): void
    {
        $before = Dataset::fromFile($this->file('{"cases": [{"id": "a", "source": "demo", "input": {}, "expected": {"priority": "high"}}]}'));
        $after = Dataset::fromFile($this->file('{"cases": [{"id": "a", "source": "demo", "input": {}, "expected": {"priority": "normal"}}]}'));
        $same = Dataset::fromFile($this->file('{"cases": [{"id": "a", "source": "demo", "input": {}, "expected": {"priority": "high"}}]}'));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $before->version);
        $this->assertNotSame($before->version, $after->version);
        $this->assertSame($before->version, $same->version);
    }

    #[Test]
    public function a_case_can_have_a_group_and_the_dataset_gives_its_groups_and_the_cases_of_one_group(): void
    {
        $dataset = Dataset::fromFile($this->file('{"cases": [
            {"id": "a", "source": "edge", "group": "answered", "input": {}, "expected": {}},
            {"id": "b", "source": "edge", "group": "none", "input": {}, "expected": {}},
            {"id": "c", "source": "edge", "group": "answered", "input": {}, "expected": {}},
            {"id": "d", "source": "edge", "input": {}, "expected": {}}
        ]}'));

        $this->assertSame('answered', $dataset->cases[0]->group);
        $this->assertNull($dataset->cases[3]->group);
        $this->assertSame(['answered', 'none'], $dataset->groups());
        $this->assertSame(['a', 'c'], array_map(fn (EvalCase $case): string => $case->id, $dataset->inGroup('answered')->all()));
        $this->assertSame([], $dataset->inGroup('off')->all());
    }

    #[Test]
    public function a_joined_dataset_changes_each_case_and_its_version_changes_with_each_of_the_two_files(): void
    {
        $answers = Dataset::fromFile($this->file('{"cases": [{"id": "a", "source": "edge", "input": {"question_id": "q"}, "expected": {}}]}'));
        $questions = Dataset::fromFile($this->file('{"cases": [{"id": "q", "source": "edge", "input": {"question": "How do I pay it?"}, "expected": {}}]}'));
        $changed = Dataset::fromFile($this->file('{"cases": [{"id": "q", "source": "edge", "input": {"question": "How do I pay?"}, "expected": {}}]}'));

        $join = fn (Dataset $questions): Dataset => $answers->joinedWith($questions, fn (EvalCase $case): EvalCase => new EvalCase(
            $case->id,
            $case->source,
            [...$case->input, 'question' => $questions->cases[0]->input['question']],
            $case->expected,
        ));

        $this->assertSame(['question_id' => 'q', 'question' => 'How do I pay it?'], $join($questions)->cases[0]->input);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $join($questions)->version);
        $this->assertNotSame($answers->version, $join($questions)->version);
        $this->assertNotSame($join($questions)->version, $join($changed)->version);
    }

    #[Test]
    public function a_file_that_does_not_exist_is_not_valid(): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage('does not exist');

        Dataset::fromFile(sys_get_temp_dir().'/no-such-dataset.json');
    }

    #[Test]
    #[DataProvider('filesThatAreNotValid')]
    public function a_file_that_is_not_a_dataset_is_not_valid(string $json, string $message): void
    {
        $this->expectException(DatasetNotValidException::class);
        $this->expectExceptionMessage($message);

        Dataset::fromFile($this->file($json));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function filesThatAreNotValid(): array
    {
        return [
            'not JSON' => ['{cases', 'The file is not JSON, or it has no case.'],
            'no list of cases' => ['{"cases": {"a": 1}}', 'The cases field must be a list.'],
            'a list at the top' => ['[1, 2]', 'The file is not JSON, or it has no case.'],
            'a value that is not an object' => ['"cases"', 'The file is not JSON, or it has no case.'],
            'no case' => ['{"cases": []}', 'The file is not JSON, or it has no case.'],
            'a case that is not an object' => ['{"cases": ["a"]}', 'The cases.0 field must be an array.'],
            'a case without an id' => ['{"cases": [{"source": "demo", "input": {}, "expected": {}}]}', 'The cases.0.id field is required.'],
            'a case without expected values' => ['{"cases": [{"id": "a", "source": "demo", "input": {}}]}', 'The cases.0.expected field must be present.'],
            'an id that is not a string' => ['{"cases": [{"id": 1, "source": "demo", "input": {}, "expected": {}}]}', 'The cases.0.id field must be a string.'],
            'an input that is not an object' => ['{"cases": [{"id": "a", "source": "demo", "input": "Hello", "expected": {}}]}', 'The cases.0.input field must be an array.'],
            'a note that is not a string' => ['{"cases": [{"id": "a", "source": "demo", "input": {}, "expected": {}, "note": 1}]}', 'The cases.0.note field must be a string.'],
            'a group that is not a string' => ['{"cases": [{"id": "a", "source": "demo", "group": 1, "input": {}, "expected": {}}]}', 'The cases.0.group field must be a string.'],
            'an empty group' => ['{"cases": [{"id": "a", "source": "demo", "group": "", "input": {}, "expected": {}}]}', 'The cases.0.group field must have a value.'],
            'one id two times' => ['{"cases": [{"id": "a", "source": "demo", "input": {}, "expected": {}}, {"id": "a", "source": "edge", "input": {}, "expected": {}}]}', 'The cases.1.id field has a duplicate value.'],
        ];
    }

    private function file(string $json): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dataset');
        file_put_contents($path, $json);

        return $this->files[] = $path;
    }
}
