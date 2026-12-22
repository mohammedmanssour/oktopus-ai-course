<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\database\factories\HelpArticleFactory;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Users\Enums\Channel;

/**
 * A help article: a text that states the rules of Oktopus for one audience. The file of the article in
 * `Modules/Support/resources/help-articles/` is the source, and ImportHelpArticles writes this row (ADR 0030).
 *
 * @property int $id
 * @property string $slug the name of the file, with no extension
 * @property string $title
 * @property HelpArticleAudience $audience the readers of the article
 * @property string $body the text of the article, in Markdown
 * @property string $content_hash the SHA-256 hash of the title, the audience, and the body
 * @property ?list<float> $embedding the vector of textToEmbed(), or null when the article has no current vector
 * @property ?string $embedding_model the embedding model that made the vector
 * @property ?string $embedded_hash the content hash of the article when its vector was made
 * @property ?Carbon $embedded_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class HelpArticle extends Model
{
    /** @use HasFactory<HelpArticleFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'title',
        'audience',
        'body',
        'content_hash',
        'embedding',
        'embedding_model',
        'embedded_hash',
        'embedded_at',
    ];

    /**
     * The vector is 1,024 numbers. It is never in an API response or a log: it is large, and it can give back a
     * part of its text.
     *
     * @var list<string>
     */
    protected $hidden = [
        'embedding',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => HelpArticleAudience::class,
            'embedding' => AsVector::class,
            'embedded_at' => 'datetime',
        ];
    }

    /**
     * The text that the embedding of the article is made from: the title and the body. The title holds the words
     * of the subject, and the body holds the rules.
     */
    public function textToEmbed(): string
    {
        return $this->title."\n\n".$this->body;
    }

    /**
     * True when the article has a vector of the current embedding model, made from its current text. The scope
     * searchable() is the same rule in SQL.
     */
    public function hasCurrentEmbedding(): bool
    {
        return $this->embedding !== null
            && $this->embedding_model === EmbedTexts::model()
            && $this->embedded_hash === $this->content_hash;
    }

    /**
     * Only the help articles that a request of this channel can read. Each read of help articles for a user goes
     * through this scope, so the access rule is a part of the SQL query and not a rule for a model.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, Channel $channel): void
    {
        $query->whereIn('audience', HelpArticleAudience::readableIn($channel));
    }

    /**
     * Only the help articles that a search can find: a vector of the current embedding model, made from the
     * current text. An article with no vector, an old vector, or a vector of a different model is not in it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function searchable(Builder $query): void
    {
        $query->whereNotNull('embedding')
            ->where('embedding_model', EmbedTexts::model())
            ->whereColumn('embedded_hash', 'content_hash');
    }

    /**
     * The help articles that need a new vector: each article that is not searchable(). Each condition handles a
     * null, so a row with a null column is in the result.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withoutCurrentEmbedding(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('embedding')
            ->orWhereNull('embedding_model')
            ->orWhere('embedding_model', '<>', EmbedTexts::model())
            ->orWhereNull('embedded_hash')
            ->orWhereColumn('embedded_hash', '<>', 'content_hash'));
    }

    protected static function newFactory(): HelpArticleFactory
    {
        return HelpArticleFactory::new();
    }
}
