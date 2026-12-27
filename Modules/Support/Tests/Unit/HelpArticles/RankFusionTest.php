<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use InvalidArgumentException;
use Modules\Support\HelpArticles\RankFusion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RankFusionTest extends TestCase
{
    /**
     * The example of ADR 0051: 7 is first in one list only, and 5 is second and third.
     */
    #[Test]
    public function an_id_in_two_lists_is_above_an_id_that_is_first_in_one_list(): void
    {
        $points = RankFusion::merge([[7, 5], [8, 9, 5]]);

        $this->assertSame([5, 7, 8, 9], array_keys($points));
        $this->assertEqualsWithDelta(1 / 62 + 1 / 63, $points[5], 1e-12);
        $this->assertEqualsWithDelta(1 / 61, $points[7], 1e-12);
    }

    #[Test]
    public function an_empty_list_changes_no_position(): void
    {
        $this->assertSame([3, 1, 2], array_keys(RankFusion::merge([[3, 1, 2], []])));
        $this->assertSame([3, 1, 2], array_keys(RankFusion::merge([[], [3, 1, 2]])));
        $this->assertSame([], RankFusion::merge([[], []]));
        $this->assertSame([], RankFusion::merge([]));
    }

    #[Test]
    public function ids_with_equal_points_keep_the_sequence_of_the_lists(): void
    {
        $this->assertSame([9, 1, 8, 2], array_keys(RankFusion::merge([[9, 8], [1, 2]])));
        $this->assertSame([1, 9, 2, 8], array_keys(RankFusion::merge([[1, 2], [9, 8]])));
    }

    #[Test]
    public function a_list_with_a_small_weight_has_a_small_vote(): void
    {
        $this->assertSame([2, 1], array_keys(RankFusion::merge([[1, 2], [2]])));
        $this->assertSame([1, 2, 3], array_keys(RankFusion::merge([[1, 2], [3]], [1.0, 0.5])));
        $this->assertSame([3, 1, 2], array_keys(RankFusion::merge([[1, 2], [3]], [1.0, 1.1])));
    }

    #[Test]
    public function an_id_two_times_in_one_list_has_one_vote_at_its_first_position(): void
    {
        $points = RankFusion::merge([[4, 4, 6]]);

        $this->assertEqualsWithDelta(1 / 61, $points[4], 1e-12);
        $this->assertEqualsWithDelta(1 / 62, $points[6], 1e-12);
    }

    #[Test]
    public function a_small_constant_gives_the_first_position_more_points(): void
    {
        $lists = [[7, 6, 5], [8, 9, 5]];

        $this->assertSame(5, array_key_first(RankFusion::merge($lists)));
        $this->assertSame(7, array_key_first(RankFusion::merge($lists, constant: 0)));
    }

    #[Test]
    public function a_constant_below_zero_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RankFusion::merge([[1]], constant: -1);
    }
}
