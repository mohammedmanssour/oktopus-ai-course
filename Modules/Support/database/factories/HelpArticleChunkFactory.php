<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\HelpArticles\ChunkerVersion;
use Modules\Support\Models\HelpArticle;
use Modules\Support\Models\HelpArticleChunk;

/**
 * Makes the first chunk of a help article: the body of the article, with a vector of the embedding model of the
 * configuration. Without an article, it makes one for riders.
 *
 * @extends Factory<HelpArticleChunk>
 */
class HelpArticleChunkFactory extends Factory
{
    protected $model = HelpArticleChunk::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'help_article_id' => HelpArticle::factory(),
            'position' => 0,
            'content' => fn (array $attributes): string => self::articleOf($attributes)->body,
            'audience' => fn (array $attributes): string => self::articleOf($attributes)->audience->value,
            'embedding' => self::firstAxis(),
            'embedding_model' => EmbedTexts::model(),
            'article_hash' => fn (array $attributes): string => self::articleOf($attributes)->content_hash,
            'text_hash' => fn (array $attributes): string => hash('sha256', $attributes['help_article_id'].' '.$attributes['position']),
            'chunker' => ChunkerVersion::current(),
        ];
    }

    /**
     * @param  list<float>  $vector
     */
    public function withVector(array $vector): static
    {
        return $this->state(['embedding' => $vector]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function articleOf(array $attributes): HelpArticle
    {
        return HelpArticle::query()->whereKey($attributes['help_article_id'])->firstOrFail();
    }

    /**
     * A unit vector with the dimensions of the configuration: 1 in the first place, and 0 in each other place.
     *
     * @return list<float>
     */
    private static function firstAxis(): array
    {
        $provider = (string) config('ai.default_for_embeddings');

        return array_pad([1.0], (int) config("ai.providers.{$provider}.models.embeddings.dimensions"), 0.0);
    }

    public function at(int $position, ?string $content = null): static
    {
        return $this->state(['position' => $position, ...($content === null ? [] : ['content' => $content])]);
    }
}
