<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Conversations\Conversation;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Writes the row of a new conversation of a user in an app, before its first turn runs (ADR 0026). The server makes
 * the id, a UUIDv7: the client gets it in the `start` part of the stream, and the inspector has it from the first
 * step.
 *
 * The title is the first words of the first question, 60 characters at most. The default of the SDK asks a second
 * model for a title, from the prompt that the agent got: a request that no report shows, made from the task line of
 * Oktopus (config/ai.php, `conversations.generate_title`).
 */
class StartConversation
{
    use AsFake,
        AsObject;

    public const int TitleLength = 60;

    public function handle(User $user, Channel $channel, string $question): Conversation
    {
        $stored = new StoredConversation;
        $stored->forceFill([
            'id' => (string) Str::uuid7(),
            'participant_type' => $user->getMorphClass(),
            'participant_id' => $user->id,
            'channel' => $channel,
            'title' => Str::limit(Str::squish($question), self::TitleLength, preserveWords: true),
        ])->save();

        return new Conversation($stored->id);
    }
}
