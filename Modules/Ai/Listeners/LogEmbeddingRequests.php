<?php

namespace Modules\Ai\Listeners;

use Laravel\Ai\Events\EmbeddingsFailed;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\GeneratingEmbeddings;
use Modules\Ai\Actions\LogEmbeddingRequest;

/**
 * Logs each embedding request of the SDK (LogEmbeddingRequest), also a request that no code of Oktopus made
 * directly: the query builder of Laravel can make one (Module 10, Lesson 4).
 *
 * The SDK dispatches GeneratingEmbeddings before the request, and EmbeddingsGenerated or EmbeddingsFailed after
 * it, with the same invocation id. The listener keeps the start time of each id until the end, so it is bound
 * scoped (AiServiceProvider): one instance for each request of the app, and for each job of a queue worker.
 */
class LogEmbeddingRequests
{
    /** @var array<string, float> the start time of each request, in seconds, by invocation id */
    private array $startedAt = [];

    /** The texts that went to the provider in this scope. The SDK does not send a text that is in its cache. */
    public int $texts = 0;

    public function started(GeneratingEmbeddings $event): void
    {
        $this->texts += count($event->prompt->inputs);
        $this->startedAt[$event->invocationId] = microtime(true);
    }

    public function generated(EmbeddingsGenerated $event): void
    {
        LogEmbeddingRequest::make()->handle(
            $event->invocationId,
            $event->provider->name(),
            $event->model,
            self::inputType($event->prompt->providerOptions),
            count($event->prompt->inputs),
            $event->response->usage->inputTokens,
            $this->durationMs($event->invocationId),
        );
    }

    public function failed(EmbeddingsFailed $event): void
    {
        LogEmbeddingRequest::make()->handle(
            $event->invocationId,
            $event->provider->name(),
            $event->model,
            self::inputType($event->prompt->providerOptions),
            count($event->prompt->inputs),
            0,
            $this->durationMs($event->invocationId),
            $event->exception::class,
        );
    }

    /**
     * The milliseconds since the start of the request; null when the start was not seen.
     */
    private function durationMs(string $invocationId): ?int
    {
        $started = $this->startedAt[$invocationId] ?? null;
        unset($this->startedAt[$invocationId]);

        return $started === null ? null : (int) round((microtime(true) - $started) * 1000);
    }

    /**
     * @param  array<string, mixed>  $providerOptions
     */
    private static function inputType(array $providerOptions): ?string
    {
        $type = $providerOptions['input_type'] ?? null;

        return is_string($type) ? $type : null;
    }
}
