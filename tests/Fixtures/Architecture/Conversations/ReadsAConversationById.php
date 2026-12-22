<?php

namespace Tests\Fixtures\Architecture\Conversations;

use Modules\Support\Actions\LoadConversation;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Models\User;

/**
 * Breaks each rule of the one entry to a stored conversation on purpose, so the architecture test can prove that it
 * catches each one.
 */
class ReadsAConversationById
{
    public function continueAnyConversation(SupportAgent $agent, User $user, string $id): void
    {
        $agent->continue($id, as: $user);
        $agent->continues(new Conversation($id));
        StoredConversation::query()->find($id);
        LoadConversation::make()->findForBackground($id);
    }
}
