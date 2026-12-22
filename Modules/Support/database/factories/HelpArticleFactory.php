<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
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
}
