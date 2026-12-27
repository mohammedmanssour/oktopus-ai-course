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
 * @property HelpArticleAudience $audience the audience that the article had when the ingestion made this text
 * @property list<float> $embedding the vector of the context header and the content (ChunkData::textToEmbed())
 * @property string $embedding_model the embedding model that made the vector
 * @property string $article_hash the content hash of the article that the chunk came from
 * @property ?string $text_hash the SHA-256 hash of the text that the vector came from; null for a row from before ADR 0040
 * @property ?string $heading the heading of the section where the chunk starts, or null before the first heading
 * @property ?string $anchor the name of that section in a link
 * @property int $section_position the place of that section in the article, from 0
 * @property string $search_vector the words of the heading and of the content for the keyword search; PostgreSQL calculates it (ADR 0050)
 * @property string $chunker the name and the settings of the chunker that made the chunk (ChunkerVersion)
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
        'text_hash',
        'heading',
        'anchor',
        'section_position',
        'chunker',
    ];

    /**
     * The vector is 1,024 numbers. It is never in an API response or a log: it is large, and it can give back a
     * part of its text. The words of the keyword search repeat the content.
     *
     * @var list<string>
     */
    protected $hidden = [
        'embedding',
        'search_vector',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'section_position' => 'integer',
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
     * scope, so the access rule is a part of the SQL query and not a rule for a model. It has two conditions (ADR 0047):
     *
     * - The audience of the chunk: who could read the text when the ingestion made it.
     * - The audience of the article: who can read the article now. The import changes it before the ingestion runs.
     *
     * So a change of the audience can hide a chunk until the ingestion ends, and it can never show one too early.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, Channel $channel): void
    {
        $query->whereIn('audience', HelpArticleAudience::readableIn($channel))
            ->whereHas('article', fn (Builder $article): Builder => $article->readableIn($channel));
    }

    /**
     * Only the chunks that a search can find: a vector of the current embedding model. A vector of a different model has
     * no meaning next to the vector of a question. A chunk of an old text or of an old chunker is in the search until
     * the ingestion replaces the set of its article (ADR 0040), so an article never has chunks of two texts.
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
