<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\Models\HelpArticle;

/**
 * Counts the help articles that a search can find, and names the others (ADR 0032). It makes no request to an AI
 * provider. It fails when an article has no current vector, so a monitor or a deploy can call it.
 */
#[Signature('support:articles:status')]
#[Description('Count the help articles with a current vector and without one.')]
class HelpArticlesStatusCommand extends Command
{
    public function handle(): int
    {
        $total = HelpArticle::query()->count();
        $without = HelpArticle::query()->withoutCurrentEmbedding()->orderBy('slug')->pluck('slug')->all();

        $this->line(sprintf('Embedding model: %s.', EmbedTexts::model()));
        $this->line(sprintf(
            'Help articles: %d. With a current vector: %d. Without: %d.',
            $total,
            $total - count($without),
            count($without),
        ));

        if ($without === []) {
            return self::SUCCESS;
        }

        $this->line('Not in the search: '.implode(', ', $without).'.');

        return self::FAILURE;
    }
}
