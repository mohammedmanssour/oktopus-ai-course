<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Each embedding of Oktopus comes from EmbedTexts (ADR 0031), and the query builder gets a vector, never a text (ADR
 * 0033). With a text, the vector methods of Laravel call the macro toEmbeddings() of the SDK: a paid request inside
 * the query, with no input type, no limits, the default timeout of 30 seconds, and the exceptions of the SDK.
 *
 * - Only EmbedTexts calls the facade Embeddings of the SDK, and no class calls toEmbeddings().
 * - No class calls SimilaritySearch::usingModel(). That tool of the SDK gives the text of the model to the query
 *   builder, and it has no access rule. A search tool gives SimilaritySearch a closure that calls an action of
 *   Oktopus (ADR 0042).
 * - Only the listed classes call a vector method of the query builder. Each one gives it the vector of EmbedTexts,
 *   and a test of the class counts its embedding requests. A new class goes on the list with such a test.
 */
class EmbeddingsComeFromEmbedTextsTest extends TestCase
{
    use ScansPhpFiles;

    /** The methods of the query builder that call toEmbeddings() when they get a text. */
    private const array VectorMethods = ['wherevectorsimilarto', 'orwherevectorsimilarto', 'wherevectordistancelessthan', 'orwherevectordistancelessthan', 'orderbyvectordistance', 'selectvectordistance'];

    /** The class that can call the SDK. */
    private const array CallTheSdk = ['Modules/Ai/Actions/EmbedTexts.php'];

    /** The classes that can build a vector query. */
    private const array BuildAVectorQuery = [
        'Modules/Support/Actions/SearchHelpArticleChunks.php',
        'Modules/Support/Actions/SearchHelpArticleChunksByKeyword.php',
    ];

    #[Test]
    public function only_embed_texts_calls_the_embeddings_of_the_sdk(): void
    {
        $this->assertSame([], $this->violations($this->appCode(), 'sdk', self::CallTheSdk), 'Make each embedding with EmbedTexts::make()->handle(). Give SimilaritySearch a closure, not a model.');
    }

    #[Test]
    public function only_the_listed_classes_build_a_vector_query(): void
    {
        $this->assertSame([], $this->violations($this->appCode(), 'query', self::BuildAVectorQuery), 'Give the query builder the vector of EmbedTexts, add the class to the list, and count its embedding requests in a test.');
    }

    #[Test]
    public function each_way_around_embed_texts_is_caught(): void
    {
        $fixtures = [dirname(__DIR__, 2).'/Fixtures/Architecture/Embeddings'];
        $fixture = 'tests/Fixtures/Architecture/Embeddings/EmbedsAQuestionInTheQuery.php';

        $this->assertSame(["{$fixture}:17 Embeddings::for", "{$fixture}:18 toEmbeddings()", "{$fixture}:20 SimilaritySearch::usingModel()"], $this->violations($fixtures, 'sdk', []));
        $this->assertSame(["{$fixture}:19 whereVectorSimilarTo()"], $this->violations($fixtures, 'query', []));
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return list<string>
     */
    private function appCode(): array
    {
        return [$this->root().'/app', $this->root().'/Modules'];
    }

    /**
     * @param  list<string>  $directories
     * @param  'sdk'|'query'  $rule
     * @param  list<string>  $permitted  the paths from the root of the project that the rule permits
     * @return list<string>
     */
    private function violations(array $directories, string $rule, array $permitted): array
    {
        $violations = [];

        foreach ($directories as $directory) {
            foreach ($this->phpFiles($directory) as $path) {
                $relative = ltrim(substr($path, strlen($this->root())), '/');

                if (in_array($relative, $permitted, true)) {
                    continue;
                }

                foreach ($this->matchesOf((string) file_get_contents($path), $rule) as [$line, $text]) {
                    $violations[] = "{$relative}:{$line} {$text}";
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<array{int, string}> the line and the text of each match of the rule
     */
    private function matchesOf(string $code, string $rule): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn (\PhpToken $token): bool => ! $token->isIgnorable()));
        $matches = [];

        foreach ($tokens as $index => $token) {
            $before = $tokens[$index - 1] ?? null;
            $after = $tokens[$index + 1] ?? null;
            $member = $tokens[$index + 2] ?? null;
            $isCalled = $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) && $after?->text === '(';

            $match = match ($rule) {
                'sdk' => match (true) {
                    $token->is(T_STRING) && $token->text === 'Embeddings' && $after?->is(T_DOUBLE_COLON) && $member !== null && strtolower($member->text) !== 'class' => "Embeddings::{$member->text}",
                    $token->is(T_STRING) && $isCalled && strtolower($token->text) === 'toembeddings' => 'toEmbeddings()',
                    $token->is(T_STRING) && $before?->is(T_DOUBLE_COLON) && $after?->text === '(' && strtolower($token->text) === 'usingmodel' && ($tokens[$index - 2] ?? null)?->text === 'SimilaritySearch' => 'SimilaritySearch::usingModel()',
                    default => null,
                },
                'query' => $token->is(T_STRING) && $isCalled && in_array(strtolower($token->text), self::VectorMethods, true)
                    ? "{$token->text}()" : null,
            };

            if ($match !== null) {
                $matches[] = [$token->line, $match];
            }
        }

        return $matches;
    }
}
