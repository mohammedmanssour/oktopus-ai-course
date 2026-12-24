<?php

namespace Modules\Ai\Support;

use Normalizer;

/**
 * The limits of one embedding request, and the most tokens that a text can have, counted with no request.
 *
 * Oktopus cannot count the tokens of the embedding model: the count of VoyageAI arrives in the response, after
 * the request. But the tokenizer of voyage-4 is byte-level, so each token holds at least one byte of the text. A
 * text of N bytes has N tokens at most, after the Unicode normalization that the tokenizer does first (NFC). The
 * input type adds a short instruction before the text, below InstructionTokens.
 *
 * The bound is safe, not exact: an English text has approximately one token for four bytes. So a text that this
 * class refuses can be one that the model takes. A text that this class accepts is never one that the model
 * refuses. A text that is near the limit must be divided into parts before its embedding (Module 12).
 */
final class EmbeddingLimits
{
    /** The tokens that VoyageAI adds before a text for its input type, with a margin (the longest has 9). */
    public const int InstructionTokens = 100;

    public function __construct(
        public readonly int $maxTextTokens,
        public readonly int $maxRequestTexts,
        public readonly int $maxRequestTokens,
    ) {}

    /**
     * The limits of the embedding model of the configuration (ai.default_for_embeddings).
     */
    public static function fromConfig(): self
    {
        $provider = (string) config('ai.default_for_embeddings');
        $model = "ai.providers.{$provider}.models.embeddings";

        return new self(
            maxTextTokens: (int) config("{$model}.max_text_tokens"),
            maxRequestTexts: (int) config("{$model}.max_request_texts"),
            maxRequestTokens: (int) config("{$model}.max_request_tokens"),
        );
    }

    /**
     * The most tokens that the text can have in a request: its bytes after NFC, and the instruction.
     */
    public static function maxTokensOf(string $text): int
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        return strlen($normalized === false ? $text : $normalized) + self::InstructionTokens;
    }

    /**
     * True when the model takes the text with no doubt.
     */
    public function fits(string $text): bool
    {
        return self::maxTokensOf($text) <= $this->maxTextTokens;
    }

    /**
     * The texts divided into requests, in their sequence: each request is below the most texts and the most tokens of
     * one request.
     *
     * @param  list<string>  $texts
     * @return list<non-empty-list<string>>
     */
    public function requests(array $texts): array
    {
        $requests = [];
        $request = [];
        $tokens = 0;

        foreach ($texts as $text) {
            $size = self::maxTokensOf($text);

            if ($request !== [] && (count($request) === $this->maxRequestTexts || $tokens + $size > $this->maxRequestTokens)) {
                $requests[] = $request;
                $request = [];
                $tokens = 0;
            }

            $request[] = $text;
            $tokens += $size;
        }

        return $request === [] ? $requests : [...$requests, $request];
    }
}
