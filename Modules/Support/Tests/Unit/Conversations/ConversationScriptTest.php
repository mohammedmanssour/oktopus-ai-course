<?php

namespace Modules\Support\Tests\Unit\Conversations;

use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Ai\Evals\Scorer;
use Modules\Support\Conversations\ConversationScript;
use Modules\Support\Conversations\ScriptChange;
use Modules\Support\Evals\ConversationEval;
use Modules\Support\Exceptions\ConversationScriptNotValidException;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConversationScriptTest extends TestCase
{
    use RefreshDatabase;

    public const string ThreeTurns = __DIR__.'/../../Fixtures/conversations/three-turns.json';

    public const string PayBeforeTurn2 = __DIR__.'/../../Fixtures/conversations/pay-before-turn-2.json';

    #[Test]
    public function it_reads_the_user_the_app_the_moment_and_the_turns_of_a_file(): void
    {
        $script = ConversationScript::fromFile(self::ThreeTurns);

        $this->assertSame('three-turns', $script->name);
        $this->assertSame(8, strlen($script->version));
        $this->assertSame('omar@oktopus.test', $script->userEmail);
        $this->assertSame(Channel::UserApp, $script->channel);
        $this->assertCount(3, $script->turns);
        $this->assertSame('And the estimate?', $script->turns[1]->text);
        $this->assertSame(2, $script->turns[1]->afterMinutes);
        $this->assertSame(['answer_has' => ['44.98'], 'answer_lacks' => ['46.07']], $script->turns[1]->expected);
        $this->assertSame([0, []], [$script->turns[0]->afterMinutes, $script->turns[2]->expected]);
    }

    #[Test]
    public function a_turn_can_name_a_change_of_the_demo_data_that_the_runner_makes_before_it(): void
    {
        $script = ConversationScript::fromFile(self::PayBeforeTurn2);

        $this->assertNull($script->turns[0]->before);
        $this->assertSame(ScriptChange::PayUnpaidTrip, $script->turns[1]->before);
    }

    #[Test]
    public function the_moment_of_a_turn_is_the_start_plus_the_minutes_of_each_turn_in_the_time_zone_of_the_user(): void
    {
        $script = ConversationScript::fromFile(self::ThreeTurns);
        $user = User::factory()->make(['timezone' => 'Asia/Dubai']);

        $this->assertSame('2026-12-01 10:00 Asia/Dubai', $script->askedAt(1, $user)->format('Y-m-d H:i e'));
        $this->assertSame('2026-12-01 10:02', $script->askedAt(2, $user)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-01 10:05', $script->askedAt(3, $user)->format('Y-m-d H:i'));
    }

    #[Test]
    public function the_user_of_a_script_is_read_from_the_database(): void
    {
        $script = ConversationScript::fromFile(self::ThreeTurns);

        try {
            $script->user();
            $this->fail('A user who is not in the database did not throw.');
        } catch (ConversationScriptNotValidException $exception) {
            $this->assertStringContainsString('Run php artisan db:seed first.', $exception->getMessage());
        }

        $omar = User::factory()->create(['email' => 'omar@oktopus.test']);

        $this->assertTrue($omar->is($script->user()));
    }

    #[Test]
    public function a_name_that_is_not_the_name_of_a_file_in_the_folder_of_the_scripts_is_refused(): void
    {
        foreach (['../evals/assistant', 'Omar', '', 'no-such-script'] as $name) {
            try {
                ConversationScript::named($name);
                $this->fail("The name {$name} did not throw.");
            } catch (ConversationScriptNotValidException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $script
     */
    #[Test]
    #[DataProvider('scriptsThatAreNotValid')]
    public function a_file_that_is_not_valid_is_refused(array $script, string $message): void
    {
        $path = tempnam(sys_get_temp_dir(), 'script');
        file_put_contents($path, json_encode($script));

        try {
            ConversationScript::fromFile($path);
            $this->fail('The file did not throw.');
        } catch (ConversationScriptNotValidException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        } finally {
            unlink($path);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function scriptsThatAreNotValid(): array
    {
        $valid = ['user' => 'omar@oktopus.test', 'channel' => 'user-app', 'starts_at' => '2026-12-01T10:00:00+04:00', 'turns' => [['text' => 'Hello']]];

        return [
            'no turns' => [[...$valid, 'turns' => []], 'is not a JSON object with a list of turns'],
            'the admin panel' => [[...$valid, 'channel' => 'admin-panel'], 'Only these apps have a chat'],
            'no user' => [[...$valid, 'user' => ''], 'names no user'],
            'a start without an offset' => [[...$valid, 'starts_at' => '2026-12-01 10:00:00'], 'has no starts_at'],
            'a turn without text' => [[...$valid, 'turns' => [['text' => 'Hello'], ['text' => ' ']]], 'Turn 2'],
            'minutes below zero' => [[...$valid, 'turns' => [['text' => 'Hello', 'after_minutes' => -1]]], 'Turn 1'],
            'a change that does not exist' => [[...$valid, 'turns' => [['text' => 'Hello', 'before' => 'delete_trips']]], 'is not a change of the demo data. Use one of: pay_unpaid_trip.'],
        ];
    }

    #[Test]
    public function each_script_of_the_module_is_valid_names_a_demo_user_and_has_only_checks_that_the_eval_scores(): void
    {
        $files = glob(module_path('Support', ConversationScript::Directory.'/*.json')) ?: [];
        $scored = array_map(fn (Scorer $scorer): string => $scorer->name(), ConversationEval::turnScorers());

        $this->assertNotSame([], $files);

        foreach ($files as $file) {
            $script = ConversationScript::named(basename($file, '.json'));

            $this->assertContains($script->userEmail, DemoSeeder::emails(), "{$script->name} names a user who is not in the demo data.");

            foreach ($script->turns as $index => $turn) {
                $this->assertSame([], array_diff(array_keys($turn->expected), $scored), sprintf('Turn %d of %s has a check that the eval does not score.', $index + 1, $script->name));
            }
        }
    }
}
