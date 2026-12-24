<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Ai\Actions\EmbedTexts;
use Modules\Support\database\factories\HelpArticleChunkFactory;
use Modules\Support\Enums\HelpArticleAudience;
use Modules\Users\Enums\Channel;

/**
 * A chunk of a help article: a part of its text with its own vector (ADR 0037). The chunk is the unit of the search
 * and of the prompt. The article stays the unit of the access rule and of the source of an answer.
 * IngestHelpArticle writes the rows.
 *
 * @property int $id
 * @property int $help_article_id
 * @property int $position the place of the chunk in its article, from 0
 * @property string $content the text of the chunk, as it goes into a prompt
 * @property HelpArticleAudience $audience a copy of the audience of the article
 * @property list<float> $embedding the vector of the content
 * @property string $embedding_model the embedding model that made the vector
 * @property string $article_hash the content hash of the article that the chunk came from
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read HelpArticle $article
 */
class HelpArticleChunk extends Model
{
    /** @use HasFactory<HelpArticleChunkFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'help_article_id',
        'position',
        'content',
        'audience',
        'embedding',
        'embedding_model',
        'article_hash',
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
            'position' => 'integer',
            'audience' => HelpArticleAudience::class,
            'embedding' => AsVector::class,
        ];
    }

    /**
     * @return BelongsTo<HelpArticle, $this>
     */
    public function article(): BelongsTo
    {
        return $this->belongsTo(HelpArticle::class, 'help_article_id');
    }

    /**
     * Only the chunks that a request of this channel can read. Each read of chunks for a user goes through this
     * scope, so the access rule is a part of the SQL query and not a rule for a model. The audience is a column of
     * the chunk: the filter needs no join.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, Channel $channel): void
    {
        $query->whereIn('audience', HelpArticleAudience::readableIn($channel));
    }

    /**
     * Only the chunks that a search can find: a vector of the current embedding model. A vector of a different
     * model has no meaning next to the vector of a question.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function searchable(Builder $query): void
    {
        $query->where('embedding_model', EmbedTexts::model());
    }

    protected static function newFactory(): HelpArticleChunkFactory
    {
        return HelpArticleChunkFactory::new();
    }
}
