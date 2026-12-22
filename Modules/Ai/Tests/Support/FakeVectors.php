<?php

namespace Modules\Ai\Tests\Support;

use Laravel\Ai\Embeddings;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use RuntimeException;

/**
 * Fake embeddings that a test controls. The test gives a short direction for each text, for example [1, 0] and
 * [0.9, 0.1], and the fake returns a unit vector in that direction, with the dimensions of the configuration.
 * So the test decides which texts are near each other, and the result is the same on each run.
 *
 * The default fake of the SDK returns random vectors. A search test with random vectors passes or fails by chance.
 * A text that has no direction fails the test, with the text in the error.
 */
final class FakeVectors
{
    /**
     * Fakes the embeddings: each text of a request gets the vector of its direction.
     *
     * @param  array<string, list<float|int>>  $directions  by text: the first numbers of its vector; the others are 0
     */
    public static function fake(array $directions): void
    {
        $dimensions = self::dimensions();

        Embeddings::fake(fn (EmbeddingsPrompt $prompt): array => array_map(
            fn (string $input): array => self::vector(
                $directions[$input] ?? throw new RuntimeException("FakeVectors has no direction for the text: {$input}"),
                $dimensions,
            ),
            $prompt->inputs,
        ));
    }

    /**
     * A unit vector in the given direction, with the dimensions of the configuration.
     *
     * @param  list<float|int>  $direction
     * @return list<float>
     */
    public static function vector(array $direction, ?int $dimensions = null): array
    {
        $dimensions ??= self::dimensions();
        $values = array_map(floatval(...), array_pad(array_slice($direction, 0, $dimensions), $dimensions, 0.0));
        $length = sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $values)));

        if ($length === 0.0) {
            throw new RuntimeException('A direction of zeros has no vector.');
        }

        return array_map(fn (float $value): float => $value / $length, $values);
    }

    private static function dimensions(): int
    {
        $provider = (string) config('ai.default_for_embeddings');

        return (int) config("ai.providers.{$provider}.models.embeddings.dimensions");
    }
}
