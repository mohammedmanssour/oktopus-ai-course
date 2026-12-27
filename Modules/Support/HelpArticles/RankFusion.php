<?php

namespace Modules\Support\HelpArticles;

use InvalidArgumentException;

/**
 * Merges ranked lists into one list with reciprocal rank fusion (ADR 0051). A list gives each of its ids the points
 * weight / (constant + position), and the points of an id are added. Only the position counts: the scores of two
 * searches have two scales, so their sum has no meaning.
 *
 * The constant makes the first positions of a list almost equal. With 60, position 1 gives 0.0164 and position 2 gives
 * 0.0161. So an id in two lists is above an id that is first in one list only.
 *
 * It is a pure class: it reads no database and no configuration.
 */
final class RankFusion
{
    /** The constant of the paper that describes the method (Cormack, Clarke, and Büttcher, 2009). */
    public const int Constant = 60;

    /**
     * @param  list<array<int, int>>  $lists  the ids of each list, the best first
     * @param  list<float>  $weights  the weight of each list, in the same sequence; 1 for a list with no weight
     * @return array<int, float> the points by the id, the best first. Ids with equal points keep the sequence of the lists.
     */
    public static function merge(array $lists, array $weights = [], int $constant = self::Constant): array
    {
        if ($constant < 0) {
            throw new InvalidArgumentException('The constant of the rank fusion must be 0 or more.');
        }

        $points = [];

        foreach ($lists as $list => $ids) {
            foreach (array_values(array_unique($ids)) as $index => $id) {
                $points[$id] = ($points[$id] ?? 0.0) + ($weights[$list] ?? 1.0) / ($constant + $index + 1);
            }
        }

        arsort($points);

        return $points;
    }
}
