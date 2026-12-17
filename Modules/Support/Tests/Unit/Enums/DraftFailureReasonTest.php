<?php

namespace Modules\Support\Tests\Unit\Enums;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use LogicException;
use Modules\Support\Enums\DraftFailureReason;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DraftFailureReasonTest extends TestCase
{
    #[Test]
    public function an_error_of_the_ai_provider_is_a_provider_error(): void
    {
        $this->assertSame(DraftFailureReason::ProviderError, DraftFailureReason::fromException(ProviderConnectionException::forProvider('anthropic')));
        $this->assertSame(DraftFailureReason::ProviderError, DraftFailureReason::fromException(RateLimitedException::forProvider('anthropic')));
        $this->assertSame(DraftFailureReason::ProviderError, DraftFailureReason::fromException(new RequestException(new Response(new \GuzzleHttp\Psr7\Response(401)))));
    }

    #[Test]
    public function a_timeout_of_the_worker_and_a_worker_that_died_are_a_stopped_worker(): void
    {
        $this->assertSame(DraftFailureReason::WorkerStopped, DraftFailureReason::fromException(new TimeoutExceededException));
        $this->assertSame(DraftFailureReason::WorkerStopped, DraftFailureReason::fromException(new MaxAttemptsExceededException));
    }

    #[Test]
    public function each_other_exception_is_an_error(): void
    {
        $this->assertSame(DraftFailureReason::Error, DraftFailureReason::fromException(new LogicException('A defect.')));
    }
}
