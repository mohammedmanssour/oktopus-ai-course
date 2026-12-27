<?php

namespace Modules\Ai\Listeners;

use Laravel\Ai\Events\Reranked;
use Laravel\Ai\Events\Reranking;
use Laravel\Ai\Events\RerankingFailed;
use Modules\Ai\Actions\LogRerankingRequest;

/**
 * Logs each reranking request of the SDK (LogRerankingRequest). The SDK dispatches Reranking before the request, and
 * Reranked or RerankingFailed after it, with the same invocation id. The listener keeps the start time of each id until
 * the end, so it is bound scoped (AiServiceProvider).
 */
class LogRerankingRequests
{
    /** @var array<string, float> the start time of each request, in seconds, by invocation id */
    private array $startedAt = [];

    /** The tokens of the requests of this scope. Scores from the cache are not in it. A command reads it for its cost. */
    public int $tokens = 0;

    public function started(Reranking $event): void
    {
        $this->startedAt[$event->invocationId] = microtime(true);
    }

    public function reranked(Reranked $event): void
    {
        $this->tokens += $event->response->usage->inputTokens;

        LogRerankingRequest::make()->handle(
            $event->invocationId,
            $event->provider->name(),
            $event->model,
            count($event->prompt->documents),
            $event->response->usage->inputTokens,
            $this->durationMs($event->invocationId),
        );
    }

    public function failed(RerankingFailed $event): void
    {
        LogRerankingRequest::make()->handle(
            $event->invocationId,
            $event->provider->name(),
            $event->model,
            count($event->prompt->documents),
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
}
