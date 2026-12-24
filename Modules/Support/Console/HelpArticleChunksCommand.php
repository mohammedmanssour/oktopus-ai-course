<?php

namespace Modules\Support\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Support\Data\ChunkData;
use Modules\Support\HelpArticles\ChunkCuts;
use Modules\Support\HelpArticles\Chunker;
use Modules\Support\HelpArticles\CleanText;
use Modules\Support\HelpArticles\MarkdownChunker;
use Modules\Support\Models\HelpArticle;

/**
 * Shows the chunks that the current chunker makes from the rows of the help articles (ADR 0038). Read them before an
 * ingestion: a cut in a bad place is easy to see here, and hard to see in a score.
 *
 * It runs the stages load, clean, and chunk of the ingestion. It makes no request and writes nothing, so it does not
 * read the chunks that the search uses now.
 */
#[Signature('support:articles:chunks
    {slug? : The article whose chunks are printed}
    {--all : Print one line for each article: its chunks, their sizes, and the chunks with a cut table or a cut list}')]
#[Description('Show the chunks that the current chunker makes from the help articles, with their sizes and their cuts. It makes no request and writes nothing.')]
class HelpArticleChunksCommand extends Command
{
    private const string Row = '%-40s  %6s  %8s  %7s  %10s  %9s';

    public function handle(Chunker $chunker): int
    {
        $slug = $this->argument('slug');

        if (($slug === null) === ! $this->option('all')) {
            $this->error('Give a slug or --all.');

            return self::INVALID;
        }

        $articles = HelpArticle::query()->when($slug !== null, fn ($query) => $query->where('slug', $slug))->orderBy('slug')->get();

        if ($articles->isEmpty()) {
            $this->error($slug === null ? 'The table has no help article. Run support:articles:import first.' : "No help article has the slug {$slug}.");

            return self::INVALID;
        }

        $this->line('Chunker: '.json_encode($chunker->settings(), JSON_THROW_ON_ERROR));

        if ($slug !== null) {
            foreach ($chunker->chunk(CleanText::clean($articles->sole()->body)) as $chunk) {
                $this->newLine();
                $this->line(sprintf('--- %s#%d: %d estimated tokens. Context header: %s ---', $slug, $chunk->position, MarkdownChunker::tokens($chunk->content), $chunk->contextHeader($articles->sole()->title)));
                $this->getOutput()->writeln($chunk->content, $this->getOutput()::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        $this->line(sprintf(self::Row, 'Article', 'Chunks', 'Smallest', 'Largest', 'Cut tables', 'Cut lists'));
        $sizes = [];
        $tables = 0;
        $lists = 0;

        foreach ($articles as $article) {
            $text = CleanText::clean($article->body);
            $chunks = $chunker->chunk($text);
            $cuts = ChunkCuts::of($text, $chunks);
            $tokens = array_map(fn (ChunkData $chunk): int => MarkdownChunker::tokens($chunk->content), $chunks);
            $this->line(sprintf(self::Row, $article->slug, count($chunks), min($tokens ?: [0]), max($tokens ?: [0]), $cuts->tables, $cuts->lists));

            $sizes = [...$sizes, ...$tokens];
            $tables += $cuts->tables;
            $lists += $cuts->lists;
        }

        $this->line(sprintf(self::Row, 'Total', count($sizes), min($sizes ?: [0]), max($sizes ?: [0]), $tables, $lists));

        return self::SUCCESS;
    }
}
