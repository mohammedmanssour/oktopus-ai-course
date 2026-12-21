<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Makes a stored conversation of a rider in the user app, with no message.
 *
 * @extends Factory<StoredConversation>
 */
class StoredConversationFactory extends Factory
{
    protected $model = StoredConversation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'participant_type' => (new User)->getMorphClass(),
            'participant_id' => User::factory(),
            'channel' => Channel::UserApp,
            'title' => 'What was the final fare of my last trip?',
        ];
    }

    public function ownedBy(User $user): static
    {
        return $this->state(['participant_id' => $user->id]);
    }

    public function inDriverApp(): static
    {
        return $this->state(['channel' => Channel::DriverApp]);
    }
}
