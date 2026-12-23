<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Support\Actions\DeleteConversation;
use Modules\Support\Actions\LoadConversation;
use Modules\Support\Conversations\ContextLimit;
use Modules\Support\Conversations\ConversationLock;
use Modules\Support\Conversations\Transcript;
use Modules\Support\Exceptions\ConversationBusyException;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Transformers\ConversationTransformer;
use Modules\Users\Data\CredentialData;

/**
 * The stored conversations of a user, for the client (ADR 0028): the list, the transcript, and the deletion. The two
 * apps use this controller. The user and the app come from the credential.
 *
 * The route binding of `{conversation}` reads the conversation with LoadConversation::find() (ADR 0027): a
 * conversation of a different user, of the other app, a deleted one, and an unknown id each give the same 404,
 * before this controller runs.
 *
 * The routes read stored rows. They make no request to the AI provider.
 */
class ConversationsController extends Controller
{
    /** The rows of one page of a transcript: 10 turns. A turn is two rows, so a page never cuts a turn. */
    public const int RowsPerPage = 20;

    /**
     * The conversations of the user in this app, the one with the newest turn first, 20 for each page. A
     * conversation with no turn is not in the list.
     */
    public function index(Request $request): JsonResponse
    {
        $conversations = LoadConversation::make()->latestFor($this->credential($request)->user, $this->credential($request)->channel, cursor: $this->cursor($request));

        return fractal()
            ->collection($conversations->items())
            ->transformWith(new ConversationTransformer)
            ->addMeta(['next_cursor' => $conversations->nextCursor()?->encode()])
            ->respond();
    }

    /**
     * One page of the transcript, the newest turns. `meta.next_cursor` gives the page of the older turns. The
     * messages of a page are the oldest first, as the page shows them.
     *
     * `is_running` is true while a run of the conversation is in progress: the client polls this route until it is
     * false, and then shows the turn. `context` is the state before the next turn (ContextLimit::stateBefore()).
     */
    public function show(Request $request, StoredConversation $conversation): JsonResponse
    {
        $credential = $this->credential($request);
        $page = LoadConversation::make()->transcriptPage($conversation, self::RowsPerPage, $this->cursor($request));
        $state = ContextLimit::stateBefore($credential->user, $credential->channel, LoadConversation::make()->handle($conversation));

        return response()->json([
            'data' => [
                ...(new ConversationTransformer)->transform($conversation),
                'is_running' => ConversationLock::isHeld($conversation->id),
                'context' => [
                    'share' => $state['contextShare'],
                    'is_almost_full' => $state['isAlmostFull'],
                    'is_full' => $state['isFull'],
                ],
                'messages' => Transcript::messages(array_reverse($page->items()), $credential->channel),
            ],
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /**
     * Deletes the conversation with its record (DeleteConversation, ADR 0027).
     *
     * @throws ConversationBusyException when a run of the conversation is in progress: 409 `conversation_busy`
     */
    public function destroy(StoredConversation $conversation): Response
    {
        DeleteConversation::make()->handle($conversation);

        return response()->noContent();
    }

    private function credential(Request $request): CredentialData
    {
        $credential = $request->credential();
        assert($credential instanceof CredentialData);

        return $credential;
    }

    private function cursor(Request $request): ?string
    {
        $cursor = $request->query('cursor');

        return is_string($cursor) ? $cursor : null;
    }
}
