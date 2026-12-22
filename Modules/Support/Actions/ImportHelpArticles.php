<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\ImportedHelpArticlesData;
use Modules\Support\Exceptions\HelpArticleFileNotValidException;
use Modules\Support\HelpArticles\HelpArticleFile;
use Modules\Support\Models\HelpArticle;

/**
 * Makes the table `help_articles` agree with the help article files of a folder (ADR 0030): a new file creates a
 * row, a changed file updates its row, and a row with no file is deleted. A file that did not change writes
 * nothing, so a second run writes nothing.
 *
 * A changed article loses its vector in the same update (ADR 0032). It is not in the search until
 * EmbedHelpArticles writes a new vector: an article with an old vector would be in the search with a wrong rank,
 * and nothing would show it. The import makes no request to an AI provider.
 *
 * The action reads and checks each file before it writes. One file that is not valid stops the import, and the
 * table does not change. A folder with no file also stops it: an empty folder is an error of the deploy, not a
 * request to delete each article.
 */
class ImportHelpArticles
{
    use AsFake;
    use AsObject;

    /** The columns of the vector of an article, with no vector. */
    private const array NoEmbedding = [
        'embedding' => null,
        'embedding_model' => null,
        'embedded_hash' => null,
        'embedded_at' => null,
    ];

    /**
     * @throws HelpArticleFileNotValidException when the folder has no file, or a file is not valid
     */
    public function handle(string $directory): ImportedHelpArticlesData
    {
        $files = $this->read($directory);

        return DB::transaction(function () use ($files): ImportedHelpArticlesData {
            $rows = HelpArticle::query()->lockForUpdate()->get()->keyBy('slug');
            $result = ImportedHelpArticlesData::fromArray([]);

            foreach ($files as $file) {
                $row = $rows->get($file->slug);

                if ($row === null) {
                    HelpArticle::query()->create($this->attributes($file));
                    $result->created[] = $file->slug;
                } elseif ($row->content_hash !== $file->contentHash()) {
                    $row->update([...$this->attributes($file), ...self::NoEmbedding]);
                    $result->changed[] = $file->slug;
                } else {
                    $result->unchanged[] = $file->slug;
                }
            }

            $result->deleted = array_values(array_diff($rows->keys()->all(), array_keys($files)));

            if ($result->deleted !== []) {
                HelpArticle::query()->whereIn('slug', $result->deleted)->delete();
            }

            return $result;
        });
    }

    /**
     * Each Markdown file of the folder, by its slug, in the sequence of the names.
     *
     * @return array<string, HelpArticleFile>
     *
     * @throws HelpArticleFileNotValidException
     */
    private function read(string $directory): array
    {
        $paths = glob(rtrim($directory, '/').'/*.md') ?: [];
        sort($paths);

        if ($paths === []) {
            throw new HelpArticleFileNotValidException("The folder {$directory} has no help article file. The import deletes nothing.");
        }

        $files = [];

        foreach ($paths as $path) {
            $file = HelpArticleFile::fromPath($path);
            $files[$file->slug] = $file;
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(HelpArticleFile $file): array
    {
        return [
            'slug' => $file->slug,
            'title' => $file->title,
            'audience' => $file->audience,
            'body' => $file->body,
            'content_hash' => $file->contentHash(),
        ];
    }
}
