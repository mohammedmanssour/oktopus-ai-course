<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Support\Models\SupportRequest;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * Makes a support request of a rider, from the user app, about no trip.
 *
 * @extends Factory<SupportRequest>
 */
class SupportRequestFactory extends Factory
{
    protected $model = SupportRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'channel' => Channel::UserApp,
            'trip_id' => null,
            'body' => 'Why is my final fare higher than the estimate?',
        ];
    }

    public function fromDriverApp(): static
    {
        return $this->state(['channel' => Channel::DriverApp]);
    }
}
