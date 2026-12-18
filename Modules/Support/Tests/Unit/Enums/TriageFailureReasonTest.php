<?php

namespace Modules\Support\Tests\Unit\Enums;

use LogicException;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TriageFailureReasonTest extends TestCase
{
    #[Test]
    public function an_error_of_the_ai_provider_is_a_provider_error(): void
    {
        $this->assertSame(TriageFailureReason::ProviderError, TriageFailureReason::fromException(new AiProviderUnavailableException));
        $this->assertSame(TriageFailureReason::ProviderError, TriageFailureReason::fromException(new AiProviderTimeoutException));
    }

    #[Test]
    public function each_other_exception_is_an_error(): void
    {
        $this->assertSame(TriageFailureReason::Error, TriageFailureReason::fromException(new LogicException('A defect.')));
    }

    #[Test]
    public function only_a_run_that_got_no_answer_waits_for_a_new_run(): void
    {
        $this->assertSame([TriageFailureReason::ProviderError, TriageFailureReason::Error], TriageFailureReason::withoutAnAnswer());
    }
}
