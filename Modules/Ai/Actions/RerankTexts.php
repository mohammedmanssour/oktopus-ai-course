<?php

namespace Modules\Ai\Actions;

use ErrorException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Reranking;
use Laravel\Ai\Responses\RerankingResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Data\RerankedTextsData;
use Modules\Ai\Exceptions\AiProviderTimeoutException;
use Modules\Ai\Exceptions\AiProviderUnavailableException;
use Modules\Ai\Exceptions\ModelPriceUnknownException;
use Modules\Ai\Exceptions\RerankingInputTooLargeException;
use Modules\Ai\Support\Pricing;
use Modules\Ai\Support\RerankingLimits;
use TypeError;
use UnexpectedValueException;

/**
 * Gives each text of a list a score for one query: how well the text answers it (ADR 0052). A reranker reads the query
 * and the text together. Each reranking of Oktopus comes from this action.
 *
 * - The provider is ai.default_for_reranking, and the model is in its configuration. The call names the two. A second
 *   provider has scores of a different scale, so a failover is not permitted.
 * - An empty list, an empty text, a model with no price, and a request above a limit are refused before the request.
 * - `truncation` is false: the provider refuses a text that is too long, and does not cut it silently.
 * - The scores are in the cache. The key is a hash of the model, the query, and the documents. A failure is not cached.
 * - The response must have each index one time. The SDK reads the documents by the index of the response, so a wrong
 *   index is a PHP error in the SDK. It becomes AiProviderUnavailableException, as each other failure of the provider.
 * - The timeout is for one attempt. The SDK makes a second attempt when a 429 or a 503 has the header Retry-After with 10
 *   seconds or less, and it waits that time first.
 *
 * Each request writes one log line (LogRerankingRequests).
 */
class RerankTexts
{
    use AsFake,
        AsObject;

    public function __construct(private readonly Pricing $pricing) {}

    /**
     * @param  list<string>  $texts
     * @param  int  $timeout  the most seconds of one attempt. The caller knows how long its user can wait.
     *
     * @throws InvalidArgumentException when the query, the list, or a text is empty
     * @throws RerankingInputTooLargeException when the request is above a limit of the reranking model
     * @throws ModelPriceUnknownException when the price table has no price for the reranking model
     * @throws AiProviderUnavailableException when the AI provider failed, refused, or returned wrong scores
     * @throws AiProviderTimeoutException when the AI provider did not answer in time, or could not be reached
     */
    public function handle(string $query, array $texts, int $timeout): RerankedTextsData
    {
        $this->refuseEmpty($query, $texts);
        RerankingLimits::fromConfig()->check($query, $texts);

        $model = self::model();

        if (! $this->pricing->knowsRerankingModel($model)) {
            throw ModelPriceUnknownException::forModel($model);
        }

        $cache = Cache::store((string) config('ai.caching.reranking.store'));
        $key = 'oktopus-reranking:'.hash('sha256', json_encode([$model, $query, $texts], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        /** @var ?array{scores: array<int, float>, tokens: int} $cached */
        $cached = $cache->get($key);

        if ($cached !== null) {
            return RerankedTextsData::fromArray([...$cached, 'model' => $model, 'from_cache' => true, 'cost_usd' => 0.0]);
        }

        $response = $this->request($query, $texts, $model, $timeout);
        $result = ['scores' => $this->scores($response, count($texts)), 'tokens' => $response->usage->inputTokens];
        $cache->put($key, $result, (int) config('ai.caching.reranking.seconds'));

        return RerankedTextsData::fromArray([
            ...$result,
            'model' => $model,
            'from_cache' => false,
            'cost_usd' => $this->pricing->rerankingCost($model, $result['tokens']),
        ]);
    }

    /**
     * The reranking model of the configuration.
     */
    public static function model(): string
    {
        $provider = (string) config('ai.default_for_reranking');

        return (string) config("ai.providers.{$provider}.models.reranking.default");
    }

    /**
     * @param  list<string>  $texts
     */
    private function request(string $query, array $texts, string $model, int $timeout): RerankingResponse
    {
        try {
            return Reranking::of($texts)
                ->timeout($timeout)
                ->withProviderOptions(['truncation' => false])
                ->rerank($query, (string) config('ai.default_for_reranking'), $model);
        } catch (ProviderConnectionException $exception) {
            throw new AiProviderTimeoutException($exception);
        } catch (AiException|RequestException|ErrorException|TypeError $exception) {
            throw new AiProviderUnavailableException($exception);
        }
    }

    /**
     * @return array<int, float> the score of each text by its index, the best first
     */
    private function scores(RerankingResponse $response, int $texts): array
    {
        $scores = [];

        foreach ($response->results as $result) {
            $scores[$result->index] = $result->score;
        }

        if (count($response->results) !== $texts || array_diff_key(array_fill(0, $texts, true), $scores) !== []) {
            throw new AiProviderUnavailableException(new UnexpectedValueException(
                sprintf('The AI provider returned %d scores for %d different texts of %d.', count($response->results), count($scores), $texts),
            ));
        }

        arsort($scores);

        return $scores;
    }

    /**
     * @param  list<string>  $texts
     */
    private function refuseEmpty(string $query, array $texts): void
    {
        if (trim($query) === '') {
            throw new InvalidArgumentException('Give a query to rerank for.');
        }

        if ($texts === []) {
            throw new InvalidArgumentException('Give at least one text to rerank.');
        }

        foreach ($texts as $index => $text) {
            if (trim($text) === '') {
                throw new InvalidArgumentException("The text at index {$index} is empty. An empty text has no score.");
            }
        }
    }
}
