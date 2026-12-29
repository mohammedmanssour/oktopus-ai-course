<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A chunk of a help article reaches a user only through the audience filter (ADR 0037). The chunk is the unit of the
 * search and of the prompt, and the audience is the access rule. The scope readableIn() has two conditions: the audience
 * of the chunk, and the current audience of its article (ADR 0047). A query of chunks with no filter, or with one of the
 * two conditions only, can put a chunk of an admin policy in the prompt of a rider. So the test permits a query of chunks in two lists of classes only:
 *
 * - The classes that read chunks for a user. Each one must call the scope readableIn().
 * - The classes that have no user: the ingestion, which writes the chunks, and the status command and the measure
 *   command, which count them.
 *
 * A query of chunks is a static call on the model HelpArticleChunk, or a call of the relation chunks() of an article.
 * A new class that reads chunks fails this test until it is in one of the two lists.
 */
class ChunksAreReadThroughTheAudienceTest extends TestCase
{
    use ScansPhpFiles;

    /** The classes that read chunks for a user. Each one calls readableIn(). */
    private const array ReadForAUser = [
        'Modules/Support/Actions/AddParentText.php',
        'Modules/Support/Actions/SearchHelpArticleChunks.php',
        'Modules/Support/Actions/SearchHelpArticleChunksByKeyword.php',
    ];

    /** The classes that write or count chunks, with no user. */
    private const array HaveNoUser = [
        'Modules/Support/Actions/IngestHelpArticle.php',
        'Modules/Support/Console/HelpArticlesStatusCommand.php',
        'Modules/Support/Console/MeasureRetrievalCommand.php',
    ];

    #[Test]
    public function only_the_listed_classes_query_the_chunks(): void
    {
        $this->assertSame(
            [],
            $this->queries([$this->root().'/app', $this->root().'/Modules'], [...self::ReadForAUser, ...self::HaveNoUser]),
            'Read chunks for a user with SearchHelpArticleChunks. Add a class with no user to the list HaveNoUser.',
        );
    }

    #[Test]
    public function each_class_that_reads_chunks_for_a_user_calls_the_audience_filter(): void
    {
        foreach (self::ReadForAUser as $path) {
            $this->assertTrue($this->calls((string) file_get_contents($this->root().'/'.$path), 'readableIn'), "{$path} reads chunks for a user and does not call readableIn(), which checks the audience of the chunk and of its article.");
        }
    }

    #[Test]
    public function each_query_of_chunks_with_no_filter_is_caught(): void
    {
        $fixture = 'tests/Fixtures/Architecture/Chunks/ReadsChunksWithNoAudience.php';

        $this->assertSame(["{$fixture}:16 HelpArticleChunk::query", "{$fixture}:17 chunks()"], $this->queries([dirname(__DIR__, 2).'/Fixtures/Architecture/Chunks'], []));
        $this->assertFalse($this->calls((string) file_get_contents($this->root().'/'.$fixture), 'readableIn'));
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Each query of chunks in the files of the directories, but in the permitted files, the model, and the factories.
     *
     * @param  list<string>  $directories
     * @param  list<string>  $permitted  the paths from the root of the project
     * @return list<string>
     */
    private function queries(array $directories, array $permitted): array
    {
        $found = [];

        foreach ($directories as $directory) {
            foreach ($this->phpFiles($directory) as $path) {
                $relative = ltrim(substr($path, strlen($this->root())), '/');

                if (in_array($relative, $permitted, true) || str_contains($relative, '/database/') || str_ends_with($relative, 'Models/HelpArticleChunk.php')) {
                    continue;
                }

                $tokens = $this->tokens((string) file_get_contents($path));

                foreach ($tokens as $index => $token) {
                    $before = $tokens[$index - 1] ?? null;
                    $after = $tokens[$index + 1] ?? null;
                    $member = $tokens[$index + 2] ?? null;

                    if ($token->is(T_STRING) && $token->text === 'HelpArticleChunk' && $after?->is(T_DOUBLE_COLON) && $member !== null && strtolower($member->text) !== 'class') {
                        $found[] = "{$relative}:{$token->line} HelpArticleChunk::{$member->text}";
                    }

                    if ($token->is(T_STRING) && $token->text === 'chunks' && $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && $after?->text === '(') {
                        $found[] = "{$relative}:{$token->line} chunks()";
                    }
                }
            }
        }

        return $found;
    }

    private function calls(string $code, string $method): bool
    {
        $tokens = $this->tokens($code);

        foreach ($tokens as $index => $token) {
            if ($token->is(T_STRING) && $token->text === $method && ($tokens[$index - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($tokens[$index + 1] ?? null)?->text === '(') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<\PhpToken>
     */
    private function tokens(string $code): array
    {
        return array_values(array_filter(\PhpToken::tokenize($code), fn (\PhpToken $token): bool => ! $token->isIgnorable()));
    }
}
