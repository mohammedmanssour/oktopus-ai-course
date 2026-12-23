<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Enums\DraftStatus;
use Modules\Support\Enums\SupportTask;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Users\Models\User;

/**
 * Writes a draft answer to one support request, for the admin who asked, and stores it. The caller waits for
 * the whole run, so this action is for a console command (support:draft-set). The route of the admin panel
 * uses QueueSupportRequestDraft: a request must not wait for a run of this length (ADR 0016).
 *
 * The agent runs for the writer of the support request, not for the admin who asked (ADR 0014): its tools read
 * the data of the writer, and the writer only. The admin can read every trip in the admin panel, and the agent must
 * not: the text of the support request comes from the writer, and it can name any trip. The channel of the support
 * request and the task Draft select the tool set (ADR 0020): the tools of the writer in that app, and the tools that
 * an admin reads for a draft, such as the refunds and the earlier support requests of the writer.
 *
 * The prompt has the help articles that code retrieved for the text of the writer, with the channel of the support
 * request (RetrieveHelpArticles, ADR 0034): the articles that the writer can read, and no admin policy.
 *
 * The model is the model of the draft answers in the configuration (`support.drafts.model`), which can be
 * different from the model of the direct answers. A caller that compares models names one for its call.
 *
 * Each call is one run of the agent: one request to the AI provider, plus one for each round of tool calls.
 * A call that fails stores nothing. A draft answer that stopped at the output limit is stored with is_complete
 * false: the AI provider billed it, and the admin must see that it is cut. The draft answer is never sent to
 * the writer of the support request.
 */
class DraftSupportRequestAnswer
{
    use AsFake,
        AsObject;

    public function handle(User $admin, SupportRequest $supportRequest, ?string $model = null): SupportRequestDraft
    {
        $answer = AnswerQuestion::make()
            ->usingModel($model ?? config('support.drafts.model'))
            ->actingFor($supportRequest->user)
            ->onChannel($supportRequest->channel)
            ->forTask(SupportTask::Draft)
            ->handle(SupportRequestPrompt::for($supportRequest, RetrieveHelpArticles::make()->handle($supportRequest->channel, $supportRequest->body)));

        $draft = SupportRequestDraft::query()->create([
            'support_request_id' => $supportRequest->id,
            'admin_id' => $admin->id,
            'status' => DraftStatus::Completed,
            'text' => $answer->text,
            ...$answer->meta->toArray(),
            'instructions_version' => (new SupportAgent(channel: $supportRequest->channel, task: SupportTask::Draft))->instructionsVersion(),
        ]);

        Log::info('The model wrote a draft answer.', [
            'admin_id' => $admin->id,
            'support_request_id' => $supportRequest->id,
            'instructions_version' => $draft->instructions_version,
            ...$answer->meta->toArray(),
        ]);

        return $draft;
    }
}
