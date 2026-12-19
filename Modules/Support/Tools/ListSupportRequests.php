<?php

namespace Modules\Support\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Tools\Results\SupportRequestList;
use Modules\Support\Transformers\SupportRequestTransformer;
use Modules\Support\Transformers\SupportRequestTriageTransformer;
use Modules\Users\Models\User;

/**
 * Lists the support requests of the writer for a draft answer: the newest ones, with the category, the priority,
 * and the summary of the triage of each, and never the body.
 *
 * The tool starts at the user (ADR 0014): the support requests with the id of the user, from the two apps. It has
 * no argument, so the model cannot ask for the support requests of a different user.
 *
 * An admin must know that a rider writes for the third time about one trip. A writer does not see their earlier
 * support requests in an app, so the tool is only in the tool sets of the draft answers, which an admin reads first
 * (ADR 0020). The summary is text of a user at one remove, between delimiters (SupportRequestList).
 */
final class ListSupportRequests implements Tool
{
    /**
     * The most characters of a result: SupportRequestList::MaxRows rows with the longest summary, and a margin. A
     * test holds it.
     */
    public const int MaxResultCharacters = 3_600;

    public function __construct(private readonly User $user) {}

    /**
     * The model reads this text with the instructions: it says what the tool returns and when to call it.
     */
    public function description(): string
    {
        return 'Lists the support requests of the writer, newest first, with the support request of the task: for each one the id, '
            .'the time, the app, and the category, the priority, and a summary from the triage. It has no text of the writer. '
            .'Call it once for a draft answer, to see if the writer wrote before about the same problem.';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        $query = SupportRequest::query()->where('user_id', $this->user->id);
        $requestTransformer = new SupportRequestTransformer;
        $triageTransformer = new SupportRequestTriageTransformer;

        $supportRequests = (clone $query)->with('latestTriage')->latest()->latest('id')->limit(SupportRequestList::MaxRows)->get();

        return (new SupportRequestList(
            supportRequests: array_values($supportRequests->map(fn (SupportRequest $supportRequest): array => [
                'request' => $requestTransformer->transform($supportRequest),
                'triage' => $supportRequest->latestTriage === null ? null : $triageTransformer->transform($supportRequest->latestTriage),
            ])->all()),
            all: $query->count(),
            timezone: $this->user->getTimezone(),
        ))->text();
    }
}
