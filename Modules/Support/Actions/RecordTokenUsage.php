<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AgentResponseMetaData;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Users\Models\User;

/**
 * Adds the tokens of one answer to the row of the user for today.
 *
 * It is one statement, so two answers at the same moment both count.
 */
class RecordTokenUsage
{
    use AsFake,
        AsObject;

    public function handle(User $user, AgentResponseMetaData $meta): void
    {
        QuestionTokenUsage::query()->upsert(
            [[
                'user_id' => $user->id,
                'used_on' => today()->toDateString(),
                'input_tokens' => $meta->input_tokens,
                'output_tokens' => $meta->output_tokens,
            ]],
            ['user_id', 'used_on'],
            [
                'input_tokens' => DB::raw('question_token_usages.input_tokens + excluded.input_tokens'),
                'output_tokens' => DB::raw('question_token_usages.output_tokens + excluded.output_tokens'),
            ],
        );
    }
}
