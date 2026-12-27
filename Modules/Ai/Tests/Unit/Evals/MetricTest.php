<?php

namespace Modules\Ai\Tests\Unit\Evals;

use Modules\Ai\Evals\Metric;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class MetricTest extends TestCase
{
    #[Test]
    #[TestWith([1, 1, '1/3 (33.3%)'])]
    #[TestWith([2, 2, '2/3 (66.7%)'])]
    #[TestWith([20, 2, '2/3 (66.7%)'])]
    public function the_recall_at_k_is_the_share_of_the_cases_whose_rank_is_in_the_first_k(int $k, int $correct, string $text): void
    {
        $recall = Metric::recallAt($k, [1, 2, null]);

        $this->assertSame("recall_at_{$k}", $recall->name);
        $this->assertSame([$correct, 3], [$recall->correct, $recall->cases]);
        $this->assertSame($text, $recall->text());
    }

    #[Test]
    public function the_mean_reciprocal_rank_is_the_mean_of_one_divided_by_the_rank_with_zero_for_an_absent_result(): void
    {
        $mrr = Metric::meanReciprocalRank([1, 2, null]);

        $this->assertSame(0.5, $mrr->value);
        $this->assertSame(3, $mrr->cases);
        $this->assertSame('0.500', $mrr->text());
    }

    #[Test]
    public function two_searches_with_one_recall_can_have_two_mean_reciprocal_ranks(): void
    {
        $this->assertSame(Metric::recallAt(5, [1, 1])->value, Metric::recallAt(5, [5, 5])->value);
        $this->assertSame([1.0, 0.2], [Metric::meanReciprocalRank([1, 1])->value, Metric::meanReciprocalRank([5, 5])->value]);
    }

    #[Test]
    public function with_no_case_a_metric_has_no_number(): void
    {
        foreach ([Metric::recallAt(5, []), Metric::meanReciprocalRank([])] as $metric) {
            $this->assertNull($metric->value);
            $this->assertSame(0, $metric->cases);
            $this->assertSame('-', $metric->text());
        }
    }
}
