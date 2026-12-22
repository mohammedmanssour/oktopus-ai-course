<?php

namespace Modules\Ai\Tests\Unit\Support;

use InvalidArgumentException;
use Modules\Ai\Support\Similarity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SimilarityTest extends TestCase
{
    #[Test]
    public function the_similarity_is_the_cosine_of_the_angle_between_two_vectors(): void
    {
        $this->assertEqualsWithDelta(1.0, Similarity::cosine([1, 0], [1, 0]), 1e-12);
        $this->assertEqualsWithDelta(0.0, Similarity::cosine([1, 0], [0, 1]), 1e-12);
        $this->assertEqualsWithDelta(-1.0, Similarity::cosine([1, 0], [-1, 0]), 1e-12);
        // (3 × 4 + 4 × 3) / (5 × 5)
        $this->assertEqualsWithDelta(0.96, Similarity::cosine([3, 4], [4, 3]), 1e-12);
    }

    #[Test]
    public function the_length_of_a_vector_does_not_change_the_similarity(): void
    {
        $this->assertEqualsWithDelta(1.0, Similarity::cosine([1, 1], [5, 5]), 1e-12);
        $this->assertEqualsWithDelta(Similarity::cosine([3, 4], [4, 3]), Similarity::cosine([30, 40], [4, 3]), 1e-12);
    }

    #[Test]
    public function two_vectors_of_different_lengths_have_no_similarity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Two vectors of 2 and 3 numbers have no similarity.');

        Similarity::cosine([1, 0], [1, 0, 0]);
    }

    #[Test]
    public function a_vector_of_zeros_has_no_similarity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Similarity::cosine([0, 0], [1, 0]);
    }
}
