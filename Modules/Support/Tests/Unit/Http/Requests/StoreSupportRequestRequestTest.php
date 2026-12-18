<?php

namespace Modules\Support\Tests\Unit\Http\Requests;

use Modules\Support\Data\SupportRequestData;
use Modules\Support\Http\Requests\StoreSupportRequestRequest;
use Modules\Support\Models\SupportRequest;
use MohammedManssour\FormRequestTester\TestsFormRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StoreSupportRequestRequestTest extends TestCase
{
    use TestsFormRequests;

    #[Test]
    public function a_text_of_the_maximum_length_passes(): void
    {
        $this->formRequest(StoreSupportRequestRequest::class)
            ->post(['body' => str_repeat('a', SupportRequest::MaxBodyLength)])
            ->assertValidationPassed()
            ->assertValidationData(['body']);
    }

    #[Test]
    public function the_data_object_carries_the_text_and_the_trip(): void
    {
        $request = $this->formRequest(StoreSupportRequestRequest::class)
            ->post(['body' => 'charged twice for one trip???', 'trip_id' => 236])
            ->assertValidationPassed()
            ->formRequest();

        $this->assertInstanceOf(StoreSupportRequestRequest::class, $request);
        $data = $request->toDTO();
        $this->assertInstanceOf(SupportRequestData::class, $data);
        $this->assertSame('charged twice for one trip???', $data->body);
        $this->assertSame(236, $data->trip_id);
    }

    #[Test]
    public function a_channel_and_a_user_in_the_body_do_not_reach_the_data_object(): void
    {
        $request = $this->formRequest(StoreSupportRequestRequest::class)
            ->post(['body' => 'Hello', 'channel' => 'driver-app', 'user_id' => 1])
            ->assertValidationPassed()
            ->assertValidationDataMissing(['channel', 'user_id'])
            ->formRequest();

        $this->assertInstanceOf(StoreSupportRequestRequest::class, $request);
        $this->assertSame(['body' => 'Hello', 'trip_id' => null], $request->toDTO()->toArray());
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    #[Test]
    #[DataProvider('invalidDataProvider')]
    public function it_refuses_a_text_that_is_missing_too_long_or_not_text_and_a_trip_that_is_not_a_number(array $data, array $errors): void
    {
        $this->formRequest(StoreSupportRequestRequest::class)
            ->post($data)
            ->assertValidationFailed()
            ->assertValidationErrors($errors);
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidDataProvider(): array
    {
        return [
            'no text' => [[], ['body']],
            'an empty text' => [['body' => ''], ['body']],
            'a text above the limit' => [['body' => str_repeat('a', SupportRequest::MaxBodyLength + 1)], ['body']],
            'a text that is a list' => [['body' => ['a']], ['body']],
            'a trip that is not a number' => [['body' => 'Hello', 'trip_id' => 'abc'], ['trip_id']],
        ];
    }
}
