<?php

namespace Modules\Ai\Evals;

/**
 * An eval that gives numbers next to its passed fields, such as the recall and the mean reciprocal rank of a search (ADR
 * 0049). A field says if one case passed. A metric is one number for a set of cases.
 *
 * The metrics come from the stored answers of the cases, and they are not stored. So ai:eval, ai:eval:show, and
 * ai:eval:compare calculate them in the same way, for a run and for each of its groups, and a new metric also reads the
 * old runs whose answers have its values.
 */
interface HasMetrics
{
    /**
     * The metrics of these cases, always with the same names in the same sequence. An answer is null when the case has an
     * error or an answer that the app refused: it is not in a metric.
     *
     * @param  list<?array<string, mixed>>  $answers  the value of the output of each case (Output::$value)
     * @return list<Metric>
     */
    public function metrics(array $answers): array;
}
