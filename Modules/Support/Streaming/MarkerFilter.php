<?php

namespace Modules\Support\Streaming;

use Modules\Support\HelpArticles\AnswerSources;

/**
 * Removes the markers of an answer from its text while the model writes it (ADR 0048). One filter reads one text of the
 * stream.
 *
 * A marker can arrive in many deltas, and no delta then has the complete marker. So push() returns only the text that
 * no later delta can change, and it holds the rest:
 *
 * - from a `[` that can still become a marker, until the text shows that it is one or that it is not one;
 * - the spaces and the empty lines at the end, because a marker after them removes them.
 *
 * Each other character goes out at once. A marker has a maximum length (AnswerSources::MaxSourceLength), so a `[` with
 * no end does not hold the answer.
 *
 * The texts that push() returned, joined, are AnswerSources::withoutMarkers() of the complete text, for each way to
 * divide the text. MarkerFilterTest holds this. So the stream and the transcript show the same text. The filter needs
 * no last step: what it still holds when the text ends is a cut marker or empty lines, and withoutMarkers() removes
 * the two.
 */
final class MarkerFilter
{
    private string $held = '';

    /**
     * Takes the next delta, and returns the text that is safe to send. The text can be empty.
     */
    public function push(string $delta): string
    {
        $text = $this->held.$delta;
        $open = AnswerSources::openMarkerAt($text) ?? strlen($text);

        $ready = AnswerSources::withoutCompleteMarkers(substr($text, 0, $open));
        $safe = rtrim($ready);

        $this->held = substr($ready, strlen($safe)).substr($text, $open);

        return AnswerSources::withoutExtraLines($safe);
    }
}
