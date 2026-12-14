<?php

namespace Modules\Support\Tests\Unit\Http\Requests;

use Modules\Support\Data\SupportRequestFilterData;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Http\Requests\IndexSupportRequestsRequest;
use MohammedManssour\FormRequestTester\TestsFormRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class IndexSupportRequestsRequestTest extends TestCase
{
    use TestsFormRequests;

    #[Test]
    public function a_list_with_no_filter_passes_validation(): void
    {
        $this->formRequest(IndexSupportRequestsRequest::class)
            ->method('get')
            ->assertAuthorized()
            ->assertValidationPassed();
    }

    #[Test]
    #[DataProvider('categories')]
    public function each_category_passes_validation(string $category): void
    {
        $this->formRequest(IndexSupportRequestsRequest::class)
            ->method('get', ['category' => $category])
            ->assertValidationPassed();
    }

    #[Test]
    #[DataProvider('priorities')]
    public function each_priority_passes_validation(string $priority): void
    {
        $this->formRequest(IndexSupportRequestsRequest::class)
            ->method('get', ['priority' => $priority])
            ->assertValidationPassed();
    }

    #[Test]
    #[TestWith(['category', 'refunds'])]
    #[TestWith(['category', 'Refund'])]
    #[TestWith(['category', null])]
    #[TestWith(['category', ['refund']])]
    #[TestWith(['priority', 'critical'])]
    #[TestWith(['priority', 'URGENT'])]
    #[TestWith(['priority', 4])]
    #[TestWith(['priority', null])]
    public function a_value_that_is_not_a_case_of_its_enum_fails_validation(string $key, mixed $value): void
    {
        $this->formRequest(IndexSupportRequestsRequest::class)
            ->method('get', [$key => $value])
            ->assertValidationFailed()
            ->assertValidationErrors([$key]);
    }

    #[Test]
    public function the_data_object_has_the_filter_as_enums_and_no_other_value(): void
    {
        $filter = $this->formRequest(IndexSupportRequestsRequest::class)
            ->method('get', ['category' => 'refund', 'priority' => 'high', 'page' => 2])
            ->assertValidationPassed()
            ->assertValidationData(['category', 'priority'])
            ->assertValidationDataMissing(['page'])
            ->formRequest()
            ->toDTO();

        $this->assertInstanceOf(SupportRequestFilterData::class, $filter);
        $this->assertSame(SupportRequestCategory::Refund, $filter->category);
        $this->assertSame(SupportRequestPriority::High, $filter->priority);
    }

    #[Test]
    public function the_data_object_of_a_list_with_no_filter_has_null_for_each_value(): void
    {
        $filter = $this->formRequest(IndexSupportRequestsRequest::class)
            ->method('get')
            ->assertValidationPassed()
            ->formRequest()
            ->toDTO();

        $this->assertNull($filter->category);
        $this->assertNull($filter->priority);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function categories(): array
    {
        return collect(SupportRequestCategory::cases())
            ->mapWithKeys(fn (SupportRequestCategory $category): array => [$category->value => [$category->value]])
            ->all();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function priorities(): array
    {
        return collect(SupportRequestPriority::cases())
            ->mapWithKeys(fn (SupportRequestPriority $priority): array => [$priority->value => [$priority->value]])
            ->all();
    }
}
