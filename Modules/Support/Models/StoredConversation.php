<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Ai\Models\Conversation;
use Modules\Support\database\factories\StoredConversationFactory;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * A conversation of one user with the assistant in one app, stored on the server (ADR 0026). The row is a row of
 * the SDK table (`agent_conversations`), and the SDK writes the messages of each turn to its second table. Oktopus
 * adds the app: a conversation of the user app and a conversation of the driver app are two conversations.
 *
 * StartConversation writes the row before the first turn, and LoadConversation reads it with its history. The
 * participant is always a user of Oktopus, so `participant_id` is the id of the user.
 *
 * A conversation belongs to a user and an app (ADR 0027). The history holds the data of the user, and the tool set
 * and the instructions of a run come from the app. So each read for a request starts at ownedBy(), with the user
 * and the app of the credential.
 *
 * @property string $id a UUIDv7 that the server makes
 * @property ?string $participant_type
 * @property ?int $participant_id the id of the user
 * @property Channel $channel
 * @property string $title the first words of the first question
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at the time of the last turn: the store of the SDK updates it with each message
 */
class StoredConversation extends Conversation
{
    /** @use HasFactory<StoredConversationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
        ];
    }

    /**
     * Only the conversations of this user in this app (ADR 0027). A conversation of a different user and a
     * conversation of the other app are not found, as an unknown id.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ownedBy(Builder $query, User $user, Channel $channel): void
    {
        $query->where('participant_type', $user->getMorphClass())
            ->where('participant_id', $user->id)
            ->where('channel', $channel);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'participant_id');
    }

    /**
     * The conversation summaries, each with the turns that it covers (ADR 0023). The foreign key deletes them with
     * the conversation.
     *
     * @return HasMany<ConversationSummary, $this>
     */
    public function summaries(): HasMany
    {
        return $this->hasMany(ConversationSummary::class, 'conversation_id');
    }

    protected static function newFactory(): StoredConversationFactory
    {
        return StoredConversationFactory::new();
    }
}
