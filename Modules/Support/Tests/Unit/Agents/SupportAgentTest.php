<?php

namespace Modules\Support\Tests\Unit\Agents;

use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Modules\Support\Agents\SupportAgent;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class SupportAgentTest extends TestCase
{
    #[Test]
    public function it_has_an_output_limit(): void
    {
        $this->assertCount(1, (new ReflectionClass(SupportAgent::class))->getAttributes(MaxTokens::class));
    }

    #[Test]
    public function its_timeout_is_below_the_time_limit_of_a_request(): void
    {
        $timeout = (new ReflectionClass(SupportAgent::class))->getAttributes(Timeout::class)[0]->newInstance();

        $this->assertLessThan(config('octane.max_execution_time'), $timeout->value);
    }
}
