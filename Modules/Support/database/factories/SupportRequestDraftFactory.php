<?php

namespace Modules\Support\database\factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Users\Models\User;

/**
 * Makes a complete draft answer to a support request.
 *
 * @extends Factory<SupportRequestDraft>
 */
class SupportRequestDraftFactory extends Factory
{
    protected $model = SupportRequestDraft::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'support_request_id' => SupportRequest::factory(),
            'admin_id' => User::factory(),
            'text' => 'The final fare uses the real time of the trip. [ADMIN: compare the predicted time and the real time.]',
            'is_complete' => true,
            'model' => 'claude-sonnet-5-5',
            'input_tokens' => 2664,
            'output_tokens' => 590,
            'instructions_version' => 'a1b2c3d4',
        ];
    }
}
