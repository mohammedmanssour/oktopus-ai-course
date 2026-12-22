<?php

namespace Modules\Ai\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Support\Similarity;

/**
 * A tool for the developer: compare a query with some texts before you build a search. It embeds the query with
 * the purpose Query and the texts with the purpose Document (EmbedTexts), in two requests, and prints each text
 * with its similarity to the query, the highest first, and the tokens and the cost of the two requests.
 *
 * It embeds each text again at each run, and it stores nothing.
 */
#[Signature('ai:similarity {query : The text that searches, for example a question} {texts* : The texts to compare with the query}')]
#[Description('Print the similarity of a query to each text, with the embedding model of Oktopus.')]
class SimilarityCommand extends Command
{
    public function handle(): int
    {
        $query = (string) $this->argument('query');
        /** @var list<string> $texts */
        $texts = array_values((array) $this->argument('texts'));

        try {
            $queried = EmbedTexts::make()->handle([$query], EmbeddingPurpose::Query);
            $documents = EmbedTexts::make()->handle($texts, EmbeddingPurpose::Document);
        } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
            $this->error(sprintf('The embedding request failed: %s', $exception->getPrevious()?->getMessage() ?? $exception->getMessage()));

            return self::FAILURE;
        }

        $scores = [];

        foreach ($documents->vectors as $index => $vector) {
            $scores[$index] = Similarity::cosine($queried->vectors[0], $vector);
        }

        arsort($scores);

        $this->line(sprintf('Model: %s, %d dimensions.', $queried->model, $queried->dimensions));
        $this->line("Query: {$query}");
        $this->newLine();

        foreach ($scores as $index => $score) {
            $this->line(sprintf('  %.3f  %s', $score, $texts[$index]));
        }

        $this->newLine();
        $this->line(sprintf(
            'Tokens: %d for the query, %d for the texts. Cost: $%.7f.',
            $queried->tokens,
            $documents->tokens,
            $queried->cost_usd + $documents->cost_usd,
        ));

        return self::SUCCESS;
    }
}
