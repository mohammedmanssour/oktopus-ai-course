<?php

namespace Modules\Support\Tests\Unit\HelpArticles;

use Modules\Support\HelpArticles\RankFusion;
use Modules\Support\HelpArticles\TurnsMerge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TurnsMergeTest extends TestCase
{
    /**
     * @param  list<list<string>>  $lists
     * @param  list<string>  $merged
     */
    #[Test]
    #[DataProvider('lists')]
    public function the_lists_take_turns_and_an_id_is_there_one_time(array $lists, array $merged): void
    {
        $this->assertSame($merged, TurnsMerge::merge($lists));
    }

    /**
     * @return array<string, array{list<list<string>>, list<string>}>
     */
    public static function lists(): array
    {
        return [
            'two lists' => [[['a', 'b'], ['x', 'y']], ['a', 'x', 'b', 'y']],
            'three lists' => [[['a', 'b'], ['x'], ['p', 'q']], ['a', 'x', 'p', 'b', 'q']],
            'a list that is longer' => [[['a'], ['x', 'y', 'z']], ['a', 'x', 'y', 'z']],
            'an empty list' => [[[], ['x', 'y']], ['x', 'y']],
            'an id in two lists' => [[['a', 'g'], ['g', 'x']], ['a', 'g', 'x']],
            'one list' => [[['a', 'b']], ['a', 'b']],
            'no list' => [[], []],
        ];
    }

    /**
     * The example of ADR 0053: chunk 3 is general text. It is at position 3 for each of two questions, and it answers none.
     */
    #[Test]
    public function a_general_chunk_in_two_lists_does_not_go_above_the_best_chunk_of_each_question(): void
    {
        $this->assertSame(3, array_key_first(RankFusion::merge([[1, 2, 3], [4, 5, 3]])));
        $this->assertSame(['1', '4', '2', '5', '3'], TurnsMerge::merge([['1', '2', '3'], ['4', '5', '3']]));
    }
}
