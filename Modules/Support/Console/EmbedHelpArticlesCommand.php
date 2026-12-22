<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Support\Actions\EmbedHelpArticles;

/**
 * Writes the vectors of the help articles now, not on the queue (ADR 0032). Run it one time after the first import
 * of a new database: the seeder makes no paid request. Run it with --all after a change of the embedding model.
 */
#[Signature('support:articles:embed {--all : Embed each help article again, also an article with a current vector}')]
#[Description('Write a vector for each help article that has no current vector. This makes paid requests to the embedding provider.')]
class EmbedHelpArticlesCommand extends Command
{
    public function handle(): int
    {
        $started = microtime(true);

        try {
            $result = EmbedHelpArticles::make()->handle((bool) $this->option('all'));
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            $this->error(sprintf('The embedding request failed: %s', $exception->getPrevious()?->getMessage() ?? $exception->getMessage()));
            $this->line('The articles of the earlier requests keep their vectors. Run the command again to send the rest.');

            return self::FAILURE;
        }

        if ($result->requests === 0 && $result->too_long === []) {
            $this->line('Each help article has a current vector. No request was made.');

            return self::SUCCESS;
        }

        $this->line(sprintf(
            'Help articles embedded: %d. Requests: %d. Tokens: %s. Cost: $%.6f. Time: %.1f s.',
            count($result->embedded),
            $result->requests,
            number_format($result->tokens),
            $result->cost_usd,
            microtime(true) - $started,
        ));

        if ($result->changed !== []) {
            $this->line('Changed during the request, with no vector: '.implode(', ', $result->changed).'. Run the command again.');
        }

        if ($result->too_long !== []) {
            $this->error('Above the maximum input of the embedding model, not sent: '.implode(', ', $result->too_long).'.');
            $this->line('These articles are not in the search. Divide each one into shorter articles.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
