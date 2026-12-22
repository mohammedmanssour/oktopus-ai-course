<?php

namespace Modules\Ai\Support;

use InvalidArgumentException;

/**
 * The cosine similarity of two vectors: the cosine of the angle between them. 1 is the same direction, 0 is no
 * relation, and -1 is the opposite direction. The length of a vector does not change it.
 *
 * Compare a similarity only with a similarity of the same model, the same number of dimensions, and the same
 * input type: it is a rank, not a measure of truth.
 */
final class Similarity
{
    /**
     * @param  array<float>  $a
     * @param  array<float>  $b
     */
    public static function cosine(array $a, array $b): float
    {
        if (count($a) !== count($b) || $a === []) {
            throw new InvalidArgumentException(sprintf('Two vectors of %d and %d numbers have no similarity.', count($a), count($b)));
        }

        $dot = $lengthA = $lengthB = 0.0;

        foreach ($a as $i => $value) {
            $dot += $value * $b[$i];
            $lengthA += $value * $value;
            $lengthB += $b[$i] * $b[$i];
        }

        if ($lengthA === 0.0 || $lengthB === 0.0) {
            throw new InvalidArgumentException('A vector of zeros has no direction, so it has no similarity.');
        }

        return $dot / (sqrt($lengthA) * sqrt($lengthB));
    }
}
