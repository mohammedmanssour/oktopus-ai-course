<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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

    protected static function newFactory(): HelpArticleFactory
    {
        return HelpArticleFactory::new();
    }
}
