<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Users\Models\User;

/**
 * The tokens that the questions of one user used on one day.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $used_on the day, in the timezone of the app
 * @property int $input_tokens
 * @property int $output_tokens
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class QuestionTokenUsage extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'used_on',
        'input_tokens',
        'output_tokens',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'used_on' => 'date',
        ];
    }

    /**
     * The tokens, input plus output, that the questions of the user used today.
     */
    public static function usedToday(User $user): int
    {
        $usage = static::query()
            ->where('user_id', $user->id)
            ->whereDate('used_on', today())
            ->first();

        return $usage ? $usage->input_tokens + $usage->output_tokens : 0;
    }
}
