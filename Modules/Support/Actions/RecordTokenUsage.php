<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Users\Models\User;

/**
 * Adds the tokens of one step of a run to the row of the user for today. RecordStepTokenUsage calls it when a step
 * ends, so the row grows during a run, and a run that stops early keeps the steps that ended.
 *
 * It is one statement, so two steps at the same moment both count.
 */
class RecordTokenUsage
{
    use AsFake,
        AsObject;

    public function handle(User $user, int $inputTokens, int $outputTokens): void
    {
        QuestionTokenUsage::query()->upsert(
            [[
                'user_id' => $user->id,
                'used_on' => today()->toDateString(),
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
            ]],
            ['user_id', 'used_on'],
            [
                'input_tokens' => DB::raw('question_token_usages.input_tokens + excluded.input_tokens'),
                'output_tokens' => DB::raw('question_token_usages.output_tokens + excluded.output_tokens'),
            ],
        );
    }
}
