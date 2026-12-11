<?php

namespace Modules\Support\Tests\Unit\Actions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Support\Actions\RecordTokenUsage;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Tests\Support\MakesAnswers;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RecordTokenUsageTest extends TestCase
{
    use MakesAnswers,
        RefreshDatabase;

    #[Test]
    public function two_answers_on_one_day_give_one_row_with_the_sum(): void
    {
        $user = User::factory()->create();

        RecordTokenUsage::make()->handle($user, $this->answer(65, 596)->meta);
        RecordTokenUsage::make()->handle($user, $this->answer(57, 158)->meta);

        $usage = QuestionTokenUsage::query()->sole();
        $this->assertSame($user->id, $usage->user_id);
        $this->assertTrue($usage->used_on->isToday());
        $this->assertSame(122, $usage->input_tokens);
        $this->assertSame(754, $usage->output_tokens);
        $this->assertSame(876, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function a_new_day_gives_a_new_row(): void
    {
        $user = User::factory()->create();
        RecordTokenUsage::make()->handle($user, $this->answer(65, 596)->meta);

        $this->travelTo(now()->addDay());
        RecordTokenUsage::make()->handle($user, $this->answer(57, 158)->meta);

        $this->assertSame(2, QuestionTokenUsage::query()->count());
        $this->assertSame(215, QuestionTokenUsage::usedToday($user));
    }

    #[Test]
    public function the_usage_of_one_user_does_not_change_the_row_of_a_different_user(): void
    {
        [$user, $other] = User::factory()->count(2)->create();

        RecordTokenUsage::make()->handle($user, $this->answer(65, 596)->meta);
        RecordTokenUsage::make()->handle($other, $this->answer(57, 158)->meta);

        $this->assertSame(661, QuestionTokenUsage::usedToday($user));
        $this->assertSame(215, QuestionTokenUsage::usedToday($other));
    }

    #[Test]
    public function a_user_without_a_row_used_nothing_today(): void
    {
        $this->assertSame(0, QuestionTokenUsage::usedToday(User::factory()->create()));
    }
}
