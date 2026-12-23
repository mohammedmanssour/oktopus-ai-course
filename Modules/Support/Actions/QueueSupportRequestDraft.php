<?php

namespace Modules\Support\Actions;

use Illuminate\Broadcasting\PrivateChannel;
use Laravel\Ai\Jobs\BroadcastAgent;
use Laravel\Ai\Responses\AgentResponse;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Data\AnswerData;
use Modules\Support\Enums\DraftFailureReason;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Users\Models\User;
use Throwable;

/**
 * Starts a draft answer to one support request, for the admin who asked: it stores a pending draft, and puts the
 * run of the agent on the AI queue (ADR 0016). The request of the admin does not wait for the AI provider.
 *
 * A worker of the AI queue runs the agent as a stream, and broadcasts each event of the run to the private
 * channel of the admin, `admins.{id}`: the admin reads the text while the model writes it. Each event has the
 * invocation id of the run, and the pending draft has the same id, so the admin panel matches the two.
 *
 * The run ends in one of two callbacks, and the SDK stores them in the job. So each one is a static closure that
 * holds the id of the draft, and no object. When the run ends, then() completes the draft. When the job fails,
 * catch() marks the draft failed: the SDK calls it after the only try of the job, also for a run that the worker
 * stopped at its timeout. A queue that refuses the job marks the draft failed here, and the admin gets the error.
 *
 * The agent, its tool set, the model, and the prompt are the ones of DraftSupportRequestAnswer: the agent runs for
 * the writer of the support request (ADR 0014), in the channel of the support request, with the task Draft (ADR
 * 0020). It names no user for a token budget. The job stores the agent, so the channel and the task are enums: they
 * serialize with the job.
 *
 * The prompt holds the help articles of the text of the writer (RetrieveHelpArticles, ADR 0034). The job stores the
 * prompt, so the retrieval runs here, in the request of the admin: one request to the embedding provider, with a
 * timeout of 5 seconds, and no request for a text that the cache has. A failed search does not fail the draft.
 */
class QueueSupportRequestDraft
{
    use AsFake,
        AsObject;

    public function handle(User $admin, SupportRequest $supportRequest): SupportRequestDraft
    {
        $draft = SupportRequestDraft::query()->create([
            'support_request_id' => $supportRequest->id,
            'admin_id' => $admin->id,
            'status' => DraftStatus::Pending,
            'instructions_version' => (new SupportAgent(channel: $supportRequest->channel, task: SupportTask::Draft))->instructionsVersion(),
        ]);

        try {
            $invocationId = $this->queueRun($admin, $supportRequest, $draft->id);
        } catch (Throwable $exception) {
            FailSupportRequestDraft::make()->handle($draft, DraftFailureReason::NotQueued);

            throw $exception;
        }

        $draft->update(['invocation_id' => $invocationId]);

        return $draft;
    }

    /**
     * Builds the job of the run, and returns its invocation id. The SDK dispatches the job when the pending
     * run leaves this method.
     */
    private function queueRun(User $admin, SupportRequest $supportRequest, int $draftId): string
    {
        $agent = new SupportAgent($supportRequest->user, $supportRequest->channel, SupportTask::Draft);

        $run = $agent
            ->broadcastOnQueue(
                SupportRequestPrompt::for($supportRequest, RetrieveHelpArticles::make()->handle($supportRequest->channel, $supportRequest->body)),
                new PrivateChannel("admins.{$admin->id}"),
                model: config('support.drafts.model'),
            )
            ->then(static function (AgentResponse $response) use ($draftId): void {
                CompleteSupportRequestDraft::make()->handle(
                    SupportRequestDraft::query()->findOrFail($draftId),
                    AnswerData::fromAgentResponse($response, SupportAgent::MaxSteps),
                );
            })
            ->catch(static function (Throwable $exception) use ($draftId): void {
                FailSupportRequestDraft::make()->handle(
                    SupportRequestDraft::query()->findOrFail($draftId),
                    DraftFailureReason::fromException($exception),
                );
            })
            ->onConnection(AiQueue::Connection)
            ->onQueue(AiQueue::Queue);

        $job = $run->getJob();
        assert($job instanceof BroadcastAgent);

        return $job->invocationId;
    }
}
