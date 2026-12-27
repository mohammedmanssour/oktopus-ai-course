<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Each reranking of Oktopus comes from RerankTexts (ADR 0052). Only that class calls the facade Reranking of the SDK, and
 * no class calls a method rerank(): the macro of a collection and SimilaritySearch::rerank() make a paid request with the
 * timeout of 30 seconds, no limits, no check of the response, and the exceptions of the SDK.
 */
class RerankingsComeFromRerankTextsTest extends TestCase
{
    use ScansPhpFiles;

    private const string RerankTexts = 'Modules/Ai/Actions/RerankTexts.php';

    #[Test]
    public function only_rerank_texts_calls_the_reranker_of_the_sdk(): void
    {
        $root = dirname(__DIR__, 3);

        $this->assertSame([], $this->calls([$root.'/app', $root.'/Modules']), 'Rerank with RerankTexts::make()->handle().');
    }

    #[Test]
    public function each_way_around_rerank_texts_is_caught(): void
    {
        $fixture = 'tests/Fixtures/Architecture/Rerankings/RerankingsWithTheSdk.php';

        $this->assertSame(
            ["{$fixture}:17 Reranking::of", "{$fixture}:17 rerank()", "{$fixture}:18 rerank()", "{$fixture}:19 rerank()"],
            $this->calls([dirname(__DIR__, 2).'/Fixtures/Architecture/Rerankings']),
        );
    }

    /**
     * @param  list<string>  $directories
     * @return list<string>
     */
    private function calls(array $directories): array
    {
        $root = dirname(__DIR__, 3);
        $calls = [];

        foreach ($directories as $directory) {
            foreach ($this->phpFiles($directory) as $path) {
                $relative = ltrim(substr($path, strlen($root)), '/');

                if ($relative === self::RerankTexts) {
                    continue;
                }

                $tokens = array_values(array_filter(\PhpToken::tokenize((string) file_get_contents($path)), fn (\PhpToken $token): bool => ! $token->isIgnorable()));

                foreach ($tokens as $index => $token) {
                    $before = $tokens[$index - 1] ?? null;
                    $after = $tokens[$index + 1] ?? null;
                    $member = $tokens[$index + 2] ?? null;

                    if ($token->is(T_STRING) && $token->text === 'Reranking' && $after?->is(T_DOUBLE_COLON) && $member !== null && strtolower($member->text) !== 'class') {
                        $calls[] = "{$relative}:{$token->line} Reranking::{$member->text}";
                    }

                    if ($token->is(T_STRING) && strtolower($token->text) === 'rerank' && $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && $after?->text === '(') {
                        $calls[] = "{$relative}:{$token->line} rerank()";
                    }
                }
            }
        }

        return $calls;
    }
}
