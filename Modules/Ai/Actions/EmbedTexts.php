<?php

namespace Modules\Ai\Actions;

use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Data\EmbeddedTextsData;
use Modules\Ai\Enums\EmbeddingPurpose;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\EmbeddingInputTooLargeException;
use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Listeners\LogEmbeddingRequests;
use Modules\Ai\Support\EmbeddingLimits;
use Modules\Ai\Support\Pricing;
use UnexpectedValueException;

/**
 * Makes the embeddings of a list of texts: one vector for each text, in one request (ADR 0031). Each embedding of
 * Oktopus comes from this action, so each one has the same provider, model, and number of dimensions.
 *
 * - The provider is ai.default_for_embeddings, and the model and the dimensions are in its configuration. The
 *   call names the three. It gives no list of providers: a vector of a second provider has no meaning next to
 *   the vectors of the first, so a failover is not permitted.
 * - The purpose sets the input type, the timeout, and the lifetime in the cache (EmbeddingPurpose). Only the
 *   texts that are not in the cache go to the provider, and `sent` is their count. With each text in the cache, there
 *   is no request: the result has 0 tokens and a cost of 0, and no log line.
 * - An empty list and an empty text are refused before the request. A model with no price is refused before the
 *   request too: each request of Oktopus has a cost.
 * - A text or a request above a limit of the model is refused before the request (EmbeddingLimits). The provider
 *   refuses it each time, and a retry pays nothing back.
 * - A provider that is down or refuses becomes AiProviderUnavailableException, and a provider that is too slow
 *   or cannot be reached becomes AiProviderTimeoutException. So is a response with the wrong count of vectors
 *   or of numbers: a wrong vector must not reach a table.
 *
 * Each request writes one log line (LogEmbeddingRequests).
 */
class EmbedTexts
{
    use AsFake,
        AsObject;

    public function __construct(private readonly Pricing $pricing, private readonly LogEmbeddingRequests $requests) {}

    /**
     * @param  list<string>  $texts
     *
     * @throws InvalidArgumentException when the list or a text is empty
     * @throws EmbeddingInputTooLargeException when a text or the request is above a limit of the embedding model
     * @throws ModelPriceUnknownException when the price table has no price for the embedding model
     * @throws AiProviderUnavailableException when the AI provider failed, refused, or returned wrong vectors
     * @throws AiProviderTimeoutException when the AI provider did not answer in time, or could not be reached
     */
    public function handle(array $texts, EmbeddingPurpose $purpose): EmbeddedTextsData
    {
        $this->refuseEmptyTexts($texts);
        $this->refuseTooLargeInput($texts, EmbeddingLimits::fromConfig());

        $provider = (string) config('ai.default_for_embeddings');
        $model = self::model();
        $dimensions = (int) config("ai.providers.{$provider}.models.embeddings.dimensions");

        if (! $this->pricing->knowsEmbeddingModel($model)) {
            throw ModelPriceUnknownException::forModel($model);
        }

        $request = Embeddings::for($texts)
            ->dimensions($dimensions)
            ->timeout($purpose->timeoutSeconds())
            ->withProviderOptions($purpose->providerOptions())
            ->cache($purpose->cacheSeconds());

        $sentBefore = $this->requests->texts;

        try {
            $response = $request->generate($provider, $model);
        } catch (ProviderConnectionException $exception) {
            throw new AiProviderTimeoutException($exception);
        } catch (AiException|RequestException $exception) {
            throw new AiProviderUnavailableException($exception);
        }

        $vectors = array_values($response->embeddings);
        $this->refuseWrongVectors($vectors, count($texts), $dimensions);

        return EmbeddedTextsData::fromArray([
            'vectors' => $vectors,
            'model' => $model,
            'dimensions' => $dimensions,
            'sent' => $this->requests->texts - $sentBefore,
            'tokens' => $response->usage->inputTokens,
            'cost_usd' => $this->pricing->embeddingCost($model, $response->usage->inputTokens),
        ]);
    }

    /**
     * The embedding model of the configuration. A stored vector is comparable with a new one only when it has
     * this name.
     */
    public static function model(): string
    {
        $provider = (string) config('ai.default_for_embeddings');

        return (string) config("ai.providers.{$provider}.models.embeddings.default");
    }

    /**
     * @param  list<string>  $texts
     */
    private function refuseEmptyTexts(array $texts): void
    {
        if ($texts === []) {
            throw new InvalidArgumentException('Give at least one text to embed.');
        }

        foreach ($texts as $index => $text) {
            if (trim($text) === '') {
                throw new InvalidArgumentException("The text at index {$index} is empty. An empty text has no meaning to embed.");
            }
        }
    }

    /**
     * @param  list<string>  $texts
     */
    private function refuseTooLargeInput(array $texts, EmbeddingLimits $limits): void
    {
        $total = 0;

        foreach ($texts as $index => $text) {
            $maxTokens = EmbeddingLimits::maxTokensOf($text);

            if ($maxTokens > $limits->maxTextTokens) {
                throw EmbeddingInputTooLargeException::forText($index, $maxTokens, $limits->maxTextTokens);
            }

            $total += $maxTokens;
        }

        if (count($texts) > $limits->maxRequestTexts || $total > $limits->maxRequestTokens) {
            throw EmbeddingInputTooLargeException::forRequest(count($texts), $total, $limits);
        }
    }

    /**
     * @param  array<int, array<float>>  $vectors
     */
    private function refuseWrongVectors(array $vectors, int $texts, int $dimensions): void
    {
        if (count($vectors) !== $texts) {
            throw new AiProviderUnavailableException(new UnexpectedValueException(
                sprintf('The AI provider returned %d vectors for %d texts.', count($vectors), $texts),
            ));
        }

        foreach ($vectors as $index => $vector) {
            if (count($vector) !== $dimensions) {
                throw new AiProviderUnavailableException(new UnexpectedValueException(
                    sprintf('The vector at index %d has %d numbers, not %d.', $index, count($vector), $dimensions),
                ));
            }
        }
    }
}
