<?php

namespace Modules\Support\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Laravel\Ai\Exceptions\AiException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\EmbedHelpArticles;
use Modules\Support\Data\EmbeddedHelpArticlesData;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmbedHelpArticlesCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_prints_the_articles_the_requests_the_tokens_and_the_cost(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->with(false)->andReturn($this->embedded([
            'embedded' => ['pay-an-unpaid-trip', 'cancel-a-trip'],
            'requests' => 1,
            'tokens' => 11_523,
            'cost_usd' => 0.00069138,
        ]));

        $this->embed()
            ->expectsOutputToContain('Help articles embedded: 2. Requests: 1. Tokens: 11,523. Cost: $0.000691. Time:')
            ->assertSuccessful();
    }

    #[Test]
    public function all_embeds_each_article_again(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->once()->with(true)->andReturn($this->embedded(['embedded' => ['pay-an-unpaid-trip'], 'requests' => 1]));

        $this->embed(['--all' => true])->assertSuccessful();
    }

    #[Test]
    public function with_no_article_to_embed_it_says_that_no_request_was_made(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->andReturn($this->embedded([]));

        $this->embed()
            ->expectsOutput('Each help article has a current vector. No request was made.')
            ->assertSuccessful();
    }

    #[Test]
    public function it_names_the_articles_that_changed_during_the_request(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->andReturn($this->embedded(['changed' => ['pay-an-unpaid-trip'], 'requests' => 1]));

        $this->embed()
            ->expectsOutput('Changed during the request, with no vector: pay-an-unpaid-trip. Run the command again.')
            ->assertSuccessful();
    }

    #[Test]
    public function an_article_above_the_maximum_input_fails_the_command(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->andReturn($this->embedded(['embedded' => ['cancel-a-trip'], 'too_long' => ['refund-policy'], 'requests' => 1]));

        $this->embed()
            ->expectsOutput('Above the maximum input of the embedding model, not sent: refund-policy.')
            ->expectsOutput('These articles are not in the search. Divide each one into shorter articles.')
            ->assertFailed();
    }

    #[Test]
    public function a_provider_error_fails_the_command_with_the_error_of_the_provider(): void
    {
        EmbedHelpArticles::mock()->shouldReceive('handle')->andThrow(new AiProviderUnavailableException(new AiException('Rate limited.')));

        $this->embed()
            ->expectsOutput('The embedding request failed: Rate limited.')
            ->expectsOutput('The articles of the earlier requests keep their vectors. Run the command again to send the rest.')
            ->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function embedded(array $values): EmbeddedHelpArticlesData
    {
        return EmbeddedHelpArticlesData::fromArray($values);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function embed(array $options = []): PendingCommand
    {
        $command = $this->artisan('support:articles:embed', $options);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
