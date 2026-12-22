<?php

namespace Modules\Support\Tests\Unit\Http\Requests;

use Modules\Support\Data\HelpArticleSearchData;
use Modules\Support\Http\Requests\SearchHelpArticlesRequest;
use MohammedManssour\FormRequestTester\TestsFormRequests;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SearchHelpArticlesRequestTest extends TestCase
{
    use TestsFormRequests;

    #[Test]
    public function a_question_with_no_limit_passes_validation(): void
    {
        $this->formRequest(SearchHelpArticlesRequest::class)
            ->method('get', ['question' => 'How do I pay it?'])
            ->assertAuthorized()
            ->assertValidationPassed();
    }

    #[Test]
    #[TestWith([3])]
    #[TestWith([300])]
    public function a_question_at_the_minimum_and_at_the_maximum_length_passes_validation(int $length): void
    {
        $this->formRequest(SearchHelpArticlesRequest::class)
            ->method('get', ['question' => str_repeat('a', $length)])
            ->assertValidationPassed();
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['ok'])]
    #[TestWith([['How do I pay it?']])]
    public function a_question_that_is_missing_too_short_or_not_a_string_fails_validation(mixed $question): void
    {
        $this->formRequest(SearchHelpArticlesRequest::class)
            ->method('get', ['question' => $question])
            ->assertValidationFailed()
            ->assertValidationErrors(['question']);
    }

    #[Test]
    public function a_question_above_the_maximum_length_fails_validation(): void
    {
        $this->formRequest(SearchHelpArticlesRequest::class)
            ->method('get', ['question' => str_repeat('a', 301)])
            ->assertValidationFailed()
            ->assertValidationErrors(['question']);
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([11])]
    #[TestWith(['all'])]
    #[TestWith([2.5])]
    public function a_limit_that_is_not_a_number_from_1_to_the_maximum_fails_validation(mixed $limit): void
    {
        $this->formRequest(SearchHelpArticlesRequest::class)
            ->method('get', ['question' => 'How do I pay it?', 'limit' => $limit])
            ->assertValidationFailed()
            ->assertValidationErrors(['limit'])
            ->assertValidationErrorsMissing(['question']);
    }

    #[Test]
    public function the_data_object_has_the_question_and_the_limit_and_never_a_minimum_similarity(): void
    {
        $request = $this->formRequest(SearchHelpArticlesRequest::class)
            ->method('get', ['question' => 'How do I pay it?', 'limit' => '3', 'min_similarity' => '0', 'audience' => 'admin'])
            ->assertValidationPassed()
            ->assertValidationData(['question', 'limit'])
            ->assertValidationDataMissing(['min_similarity', 'audience'])
            ->formRequest();
        assert($request instanceof SearchHelpArticlesRequest);

        $search = $request->toDTO();

        $this->assertInstanceOf(HelpArticleSearchData::class, $search);
        $this->assertSame('How do I pay it?', $search->question);
        $this->assertSame(3, $search->limit);
        $this->assertNull($search->min_similarity);
    }
}
