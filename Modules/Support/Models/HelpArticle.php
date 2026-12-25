<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\database\factories\HelpArticleFactory;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Support\HelpArticles\ChunkerVersion;
use Modules\Users\Enums\Channel;

/**
 * A help article: a text that states the rules of Oktopus for one audience. The file of the article in
 * `Modules/Support/resources/help-articles/` is the source, and ImportHelpArticles writes this row (ADR 0030).
 *
 * The article has no vector. IngestHelpArticle divides its text into chunks, and each chunk has a vector (ADR 0037).
 *
 * @property int $id
 * @property string $slug the name of the file, with no extension
 * @property string $title
 * @property HelpArticleAudience $audience the readers of the article
 * @property string $body the text of the article, in Markdown
 * @property string $content_hash the SHA-256 hash of the title, the audience, and the body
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
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => HelpArticleAudience::class,
        ];
    }

    /**
     * The chunks of the article, in the sequence of its text.
     *
     * @return HasMany<HelpArticleChunk, $this>
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(HelpArticleChunk::class)->orderBy('position');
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
     * Only the help articles with current chunks: the article has a chunk that came from its current text, with a
     * vector of the current embedding model, and from the current chunker with its current settings (ChunkerVersion).
     * IngestHelpArticle replaces all chunks of an article in one transaction (ADR 0040), so one such chunk shows that
     * the ingestion of this text ran. A row with no text hash is from before that rule, and it is not current.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withCurrentChunks(Builder $query): void
    {
        $query->whereHas('chunks', self::currentChunks(...));
    }

    /**
     * The help articles that need an ingestion: each article that is not in withCurrentChunks(). A new article, a
     * changed article, and an article whose chunks came from a different model or a different chunker are in it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withoutCurrentChunks(Builder $query): void
    {
        $query->whereDoesntHave('chunks', self::currentChunks(...));
    }

    /**
     * @param  Builder<HelpArticleChunk>  $chunks
     */
    private static function currentChunks(Builder $chunks): void
    {
        $chunks->where('embedding_model', EmbedTexts::model())
            ->where('chunker', ChunkerVersion::current())
            ->whereNotNull('text_hash')
            ->whereColumn('help_article_chunks.article_hash', 'help_articles.content_hash');
    }

    protected static function newFactory(): HelpArticleFactory
    {
        return HelpArticleFactory::new();
    }
}
