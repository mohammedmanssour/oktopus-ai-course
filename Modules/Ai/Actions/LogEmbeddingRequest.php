<?php

namespace Modules\Ai\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Support\Pricing;
use Throwable;

/**
 * Writes one log line for one embedding request: the provider, the model, the input type, the count of texts,
 * the tokens, the cost, and the duration. A failed request gets a warning with the class of the error.
 *
 * The line has no text and no vector: a question of a user is personal data, and a vector can give back a part of
 * its text. A model with no price logs a null cost: the log line does not fail the request. Module 27 changes the
 * line into a part of a trace.
 */
class LogEmbeddingRequest
{
    use AsFake,
        AsObject;

    public function __construct(private readonly Pricing $pricing) {}

    /**
     * @param  ?string  $inputType  the input type that the request sent; null for a request without one
     * @param  ?class-string<Throwable>  $error  the exception of a failed request; null for a request that ended
     */
    public function handle(
        string $invocationId,
        string $provider,
        string $model,
        ?string $inputType,
        int $texts,
        int $tokens,
        ?int $durationMs,
        ?string $error = null,
    ): void {
        $context = [
            'invocation_id' => $invocationId,
            'provider' => $provider,
            'model' => $model,
            'input_type' => $inputType,
            'texts' => $texts,
            'duration_ms' => $durationMs,
        ];

        if ($error !== null) {
            Log::warning('An embedding request failed.', [...$context, 'error' => $error]);

            return;
        }

        Log::info('An embedding request ended.', [
            ...$context,
            'tokens' => $tokens,
            'cost_usd' => $this->pricing->knowsEmbeddingModel($model) ? round($this->pricing->embeddingCost($model, $tokens), 8) : null,
        ]);
    }
}
