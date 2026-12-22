<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Models\HelpArticle;

/**
 * Makes a help article for riders, with the content hash of its title, audience, and body.
 *
 * @extends Factory<HelpArticle>
 */
class HelpArticleFactory extends Factory
{
    protected $model = HelpArticle::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'slug' => fake()->unique()->slug(3),
            'title' => 'Pay for an unpaid trip',
            'audience' => HelpArticleAudience::Rider,
            'body' => 'Open the trip in the app, and pay the amount that it shows.',
            'content_hash' => fn (array $attributes): string => HelpArticleFile::hash(
                $attributes['title'],
                $attributes['audience'] instanceof HelpArticleAudience ? $attributes['audience'] : HelpArticleAudience::from($attributes['audience']),
                $attributes['body'],
            ),
        ];
    }

    public function forAudience(HelpArticleAudience $audience): static
    {
        return $this->state(['audience' => $audience]);
    }

    /**
     * A current embedding: the given vector, of the embedding model of the configuration, made from the current
     * text of the article.
     *
     * @param  list<float>  $vector
     */
    public function withEmbedding(array $vector): static
    {
        return $this->state([
            'embedding' => $vector,
            'embedding_model' => EmbedTexts::model(),
            'embedded_hash' => fn (array $attributes): string => $attributes['content_hash'],
            'embedded_at' => now(),
        ]);
    }
}
