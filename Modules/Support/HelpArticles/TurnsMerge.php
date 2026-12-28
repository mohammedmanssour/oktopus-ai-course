<?php

namespace Modules\Support\HelpArticles;

/**
 * Merges the ranked lists of different questions into one list, in turns (ADR 0053): the first id of each list, then the
 * second id of each list, and so on. An id that is in two lists is there one time, at its first place.
 *
 * It is not RankFusion. RankFusion merges two searches of one question, so an id in two lists has two votes, and it goes up.
 * For two different questions, an id in two lists is often a general text that answers none of them.
 *
 * It is a pure class: it reads no database and no configuration.
 */
final class TurnsMerge
{
    /**
     * @param  list<list<string>>  $lists  the ids of each list, the best first
     * @return list<string>
     */
    public static function merge(array $lists): array
    {
        $merged = [];

        for ($turn = 0; $turn < max([0, ...array_map(count(...), $lists)]); $turn++) {
            foreach ($lists as $list) {
                if (isset($list[$turn])) {
                    $merged[$list[$turn]] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($merged));
    }
}
