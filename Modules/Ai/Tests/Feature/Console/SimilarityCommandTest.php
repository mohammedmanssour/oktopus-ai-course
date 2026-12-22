<?php

namespace Modules\Ai\Tests\Feature\Console;

use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Modules\Ai\Tests\Support\FakeVectors;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SimilarityCommandTest extends TestCase
{
    #[Test]
    public function it_prints_each_text_with_its_similarity_to_the_query_the_highest_first(): void
    {
        FakeVectors::fake([
            'How do I pay it?' => [1, 0, 0],
            'Request a trip' => [0, 1, 0],
            'Cancel a trip as a rider' => [0.6, 0.8, 0],
            'Settle an unpaid trip' => [0.8, 0.6, 0],
        ]);

        $this->similarity(['How do I pay it?', 'Request a trip', 'Cancel a trip as a rider', 'Settle an unpaid trip'])
            ->expectsOutputToContain('Model: voyage-4, 1024 dimensions.')
            ->expectsOutputToContain('Query: How do I pay it?')
            ->expectsOutputToContain('  0.800  Settle an unpaid trip')
            ->expectsOutputToContain('  0.600  Cancel a trip as a rider')
            ->expectsOutputToContain('  0.000  Request a trip')
            ->expectsOutputToContain('Tokens: 0 for the query, 0 for the texts. Cost: $0.0000000.')
            ->assertSuccessful();
    }

    #[Test]
    public function the_query_and_the_texts_are_embedded_with_their_own_input_type(): void
    {
        FakeVectors::fake(['How do I pay it?' => [1, 0], 'Settle an unpaid trip' => [1, 1]]);

        $this->similarity(['How do I pay it?', 'Settle an unpaid trip'])->assertSuccessful();

        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === ['How do I pay it?'] && $prompt->providerOptions['input_type'] === 'query');
        Embeddings::assertGenerated(fn (EmbeddingsPrompt $prompt): bool => $prompt->inputs === ['Settle an unpaid trip'] && $prompt->providerOptions['input_type'] === 'document');
    }

    #[Test]
    public function a_failed_request_prints_the_error_and_fails(): void
    {
        Embeddings::fake(fn () => throw RateLimitedException::forProvider('voyageai'));

        $this->similarity(['How do I pay it?', 'Settle an unpaid trip'])
            ->expectsOutputToContain('The embedding request failed: Application rate limited by AI provider [voyageai].')
            ->assertFailed();
    }

    /**
     * @param  non-empty-list<string>  $arguments  the query, then the texts
     */
    private function similarity(array $arguments): PendingCommand
    {
        $command = $this->artisan('ai:similarity', ['query' => $arguments[0], 'texts' => array_slice($arguments, 1)]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
