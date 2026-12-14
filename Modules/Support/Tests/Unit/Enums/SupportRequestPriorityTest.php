<?php

namespace Modules\Support\Tests\Unit\Enums;

use Modules\Support\Enums\SupportRequestPriority;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestPriorityTest extends TestCase
{
    #[Test]
    public function the_ranks_put_urgent_first_and_low_last(): void
    {
        $byRank = collect(SupportRequestPriority::cases())
            ->sortByDesc(fn (SupportRequestPriority $priority): int => $priority->rank())
            ->values()
            ->all();

        $this->assertSame([
            SupportRequestPriority::Urgent,
            SupportRequestPriority::High,
            SupportRequestPriority::Normal,
            SupportRequestPriority::Low,
        ], $byRank);
    }

    #[Test]
    public function each_rank_is_different_and_above_the_zero_of_a_support_request_without_a_triage(): void
    {
        $ranks = array_map(fn (SupportRequestPriority $priority): int => $priority->rank(), SupportRequestPriority::cases());

        $this->assertSame($ranks, array_unique($ranks));
        $this->assertGreaterThan(0, min($ranks));
    }
}
