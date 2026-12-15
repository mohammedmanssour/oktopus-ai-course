<?php

namespace Modules\Support\Tests\Unit\Http\Requests;

use Modules\Support\Data\QuestionData;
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

    #[Test]
    public function a_question_with_a_trip_passes_and_the_data_object_carries_the_trip(): void
    {
        $request = $this->formRequest(StoreQuestionRequest::class)
            ->post(['question' => 'Why is my final fare higher?', 'trip_id' => 236])
            ->assertValidationPassed()
            ->assertValidationData(['question', 'trip_id'])
            ->formRequest();

        $this->assertInstanceOf(StoreQuestionRequest::class, $request);
        $data = $request->toDTO();
        $this->assertInstanceOf(QuestionData::class, $data);
        $this->assertSame('Why is my final fare higher?', $data->question);
        $this->assertSame(236, $data->trip_id);
    }

    #[Test]
    public function without_a_trip_the_data_object_has_no_trip(): void
    {
        $request = $this->formRequest(StoreQuestionRequest::class)
            ->post(['question' => 'Why is my final fare higher?'])
            ->assertValidationPassed()
            ->formRequest();

        $this->assertInstanceOf(StoreQuestionRequest::class, $request);
        $this->assertNull($request->toDTO()->trip_id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    #[Test]
    #[DataProvider('invalidDataProvider')]
    public function it_refuses_a_question_that_is_missing_too_long_or_not_text_and_a_trip_that_is_not_a_number(array $data, array $errors): void
    {
        $this->formRequest(StoreQuestionRequest::class)
            ->post($data)
            ->assertValidationFailed()
            ->assertValidationErrors($errors);
    }

    /**
     * @return array<string, array{data: array<string, mixed>, errors: list<string>}>
     */
    public static function invalidDataProvider(): array
    {
        return [
            'No question' => ['data' => [], 'errors' => ['question']],
            'An empty question' => ['data' => ['question' => ''], 'errors' => ['question']],
            'A question that is not text' => ['data' => ['question' => ['a', 'b']], 'errors' => ['question']],
            'A question that is one character too long' => ['data' => ['question' => str_repeat('a', StoreQuestionRequest::MAX_LENGTH + 1)], 'errors' => ['question']],
            'A trip id that is not a number' => ['data' => ['question' => 'Why?', 'trip_id' => 'abc'], 'errors' => ['trip_id']],
        ];
    }
}
