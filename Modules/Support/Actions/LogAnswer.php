<?php

namespace Modules\Support\Actions;

use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Modules\Support\Data\AnswerData;
use Modules\Users\Models\User;

/**
 * Writes the log lines of one answer to a question of a user: the usage and the steps, a warning when the answer
 * reached the step limit, and each tool call with its arguments. The direct answer and the stream write the same
 * lines, so the team counts them in one place.
 *
 * The question and the text of the answer are not in the log: the log names the user, and the text of a rider
 * stays out. An answer at the step limit is a warning: a feature where many answers reach the limit needs a
 * better tool result, not a higher limit.
 */
class LogAnswer
{
    use AsFake,
        AsObject;

    public function handle(User $user, AnswerData $answer): void
    {
        Log::info('The model answered a question.', ['user_id' => $user->id, ...$answer->meta->toArray()]);

        if ($answer->meta->reached_step_limit) {
            Log::warning('An answer reached the step limit of the agent.', [
                'user_id' => $user->id,
                'steps' => $answer->meta->steps,
                'tool_calls' => $answer->meta->tool_calls,
                'input_tokens' => $answer->meta->input_tokens,
            ]);
        }

        foreach ($answer->tool_calls as $toolCall) {
            Log::info('The model called a tool.', ['user_id' => $user->id, ...$toolCall->toArray()]);
        }
    }
}
