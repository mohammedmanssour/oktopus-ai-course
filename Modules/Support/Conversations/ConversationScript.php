<?php

namespace Modules\Support\Conversations;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Modules\Support\Exceptions\ConversationScriptNotValidException;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;

/**
 * A conversation script: the turns of one demo user in one app, read from a JSON file in version control
 * (`resources/conversations/`). RunConversationScript runs it against the real model, so a long conversation is a
 * run that a developer can repeat, and that an eval can score.
 *
 * The file names the user by email and the moment of the first turn, with its offset from UTC. Each turn has its
 * text and the minutes after the turn before it. A turn can name a change of the demo data, `before`, that the
 * runner makes before the turn and undoes after the run (ScriptChange). So each run of the script gives the model the same moments, and a
 * question about "last month" has the same correct answer on each day.
 *
 * The version is the first eight characters of the hash of the file, as for a dataset of an eval.
 */
final readonly class ConversationScript
{
    public const string Directory = 'resources/conversations';

    /**
     * @param  list<ScriptTurn>  $turns
     */
    private function __construct(
        public string $name,
        public string $version,
        public string $userEmail,
        public Channel $channel,
        public CarbonImmutable $startsAt,
        public array $turns,
    ) {}

    /**
     * The script with this name in the Support module: `omar-long` is `resources/conversations/omar-long.json`.
     *
     * @throws ConversationScriptNotValidException
     */
    public static function named(string $name): self
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $name) !== 1) {
            throw new ConversationScriptNotValidException("The name {$name} is not the name of a script: use lower-case letters, digits, and hyphens.");
        }

        return self::fromFile(module_path('Support', self::Directory.'/'.$name.'.json'));
    }

    /**
     * @throws ConversationScriptNotValidException when the file is missing, is not JSON, or has a value that is not valid
     */
    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new ConversationScriptNotValidException("The script file {$path} does not exist.");
        }

        $json = (string) file_get_contents($path);
        $script = json_decode($json, true);

        if (! is_array($script) || ! is_array($script['turns'] ?? null) || ! array_is_list($script['turns']) || $script['turns'] === []) {
            throw new ConversationScriptNotValidException("The script file {$path} is not a JSON object with a list of turns.");
        }

        $channel = Channel::tryFrom((string) ($script['channel'] ?? ''));

        if (! in_array($channel, [Channel::UserApp, Channel::DriverApp], true)) {
            throw new ConversationScriptNotValidException("The script file {$path} is not from the user app or the driver app. Only these apps have a chat.");
        }

        if (! is_string($script['user'] ?? null) || $script['user'] === '') {
            throw new ConversationScriptNotValidException("The script file {$path} names no user.");
        }

        return new self(
            basename($path, '.json'),
            substr(hash('sha256', $json), 0, 8),
            $script['user'],
            $channel,
            self::startsAt($script['starts_at'] ?? null, $path),
            array_map(fn (mixed $turn, int $index): ScriptTurn => self::turn($turn, $index + 1, $path), $script['turns'], array_keys($script['turns'])),
        );
    }

    /**
     * The demo user of the script.
     *
     * @throws ConversationScriptNotValidException when the user is not in the database
     */
    public function user(): User
    {
        return User::query()->where('email', $this->userEmail)->first()
            ?? throw new ConversationScriptNotValidException("The script {$this->name} names the user {$this->userEmail}, who is not in the database. Run php artisan db:seed first.");
    }

    /**
     * The moment of a turn, in the time zone of the user: the moment of the first turn, plus the minutes of each
     * turn up to this one.
     *
     * @param  int  $turn  the number of the turn, from 1
     */
    public function askedAt(int $turn, User $user): CarbonImmutable
    {
        $minutes = array_sum(array_map(fn (ScriptTurn $turn): int => $turn->afterMinutes, array_slice($this->turns, 0, $turn)));

        return $this->startsAt->addMinutes($minutes)->setTimezone($user->getTimezone());
    }

    private static function startsAt(mixed $startsAt, string $path): CarbonImmutable
    {
        try {
            $moment = is_string($startsAt) ? CarbonImmutable::createFromFormat(DATE_ATOM, $startsAt) : null;
        } catch (InvalidFormatException) {
            $moment = null;
        }

        return $moment ?? throw new ConversationScriptNotValidException("The script file {$path} has no starts_at in the form 2026-12-01T10:00:00+04:00.");
    }

    private static function turn(mixed $turn, int $number, string $path): ScriptTurn
    {
        if (! is_array($turn) || ! is_string($turn['text'] ?? null) || trim($turn['text']) === '') {
            throw new ConversationScriptNotValidException("Turn {$number} of the script file {$path} has no text.");
        }

        $afterMinutes = $turn['after_minutes'] ?? 0;
        $expected = $turn['expected'] ?? [];
        $before = isset($turn['before']) ? ScriptChange::tryFrom((string) $turn['before']) : null;

        if (! is_int($afterMinutes) || $afterMinutes < 0 || ! is_array($expected)) {
            throw new ConversationScriptNotValidException("Turn {$number} of the script file {$path} has an after_minutes or an expected that is not valid.");
        }

        if (isset($turn['before']) && $before === null) {
            $changes = implode(', ', array_column(ScriptChange::cases(), 'value'));

            throw new ConversationScriptNotValidException("Turn {$number} of the script file {$path} has a before that is not a change of the demo data. Use one of: {$changes}.");
        }

        return new ScriptTurn($turn['text'], $afterMinutes, $expected, $before);
    }
}
