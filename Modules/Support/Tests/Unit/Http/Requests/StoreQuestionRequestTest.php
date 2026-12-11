<?php

namespace Modules\Support\Tests\Unit\Http\Requests;

use Modules\Support\Http\Requests\StoreQuestionRequest;
use MohammedManssour\FormRequestTester\TestsFormRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StoreQuestionRequestTest extends TestCase
{
    use TestsFormRequests;

    #[Test]
    public function a_question_of_the_maximum_length_passes(): void
    {
        $this->formRequest(StoreQuestionRequest::class)
            ->post(['question' => str_repeat('a', StoreQuestionRequest::MAX_LENGTH)])
            ->assertValidationPassed()
            ->assertValidationData(['question']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[Test]
    #[DataProvider('invalidDataProvider')]
    public function it_refuses_a_question_that_is_missing_too_long_or_not_text(array $data): void
    {
        $this->formRequest(StoreQuestionRequest::class)
            ->post($data)
            ->assertValidationFailed()
            ->assertValidationErrors(['question']);
    }

    /**
     * @return array<string, array{data: array<string, mixed>}>
     */
    public static function invalidDataProvider(): array
    {
        return [
            'No question' => ['data' => []],
            'An empty question' => ['data' => ['question' => '']],
            'A question that is not text' => ['data' => ['question' => ['a', 'b']]],
            'A question that is one character too long' => ['data' => ['question' => str_repeat('a', StoreQuestionRequest::MAX_LENGTH + 1)]],
        ];
    }
}
