<?php

namespace Modules\Ai\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Support\Pricing;
use Throwable;

/**
 * Writes one log line for one reranking request: the provider, the model, the count of documents, the tokens, the cost,
 * and the duration. A failed request gets a warning with the class of the error. The line has no text: the query is a
 * question of a user. A model with no price logs a null cost.
 */
class LogRerankingRequest
{
    use AsFake,
        AsObject;

    public function __construct(private readonly Pricing $pricing) {}

    /**
     * @param  ?class-string<Throwable>  $error  the exception of a failed request; null for a request that ended
     */
    public function handle(
        string $invocationId,
        string $provider,
        string $model,
        int $documents,
        int $tokens,
        ?int $durationMs,
        ?string $error = null,
    ): void {
        $context = [
            'invocation_id' => $invocationId,
            'provider' => $provider,
            'model' => $model,
            'documents' => $documents,
            'duration_ms' => $durationMs,
        ];

        if ($error !== null) {
            Log::warning('A reranking request failed.', [...$context, 'error' => $error]);

            return;
        }

        Log::info('A reranking request ended.', [
            ...$context,
            'tokens' => $tokens,
            'cost_usd' => $this->pricing->knowsRerankingModel($model) ? round($this->pricing->rerankingCost($model, $tokens), 8) : null,
        ]);
    }
}
