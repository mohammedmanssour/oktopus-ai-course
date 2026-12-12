<?php

namespace Modules\Support\Console;

use Database\Seeders\SupportRequestSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;

/**
 * Writes a draft answer for each support request of the draft set, to compare two models or two versions
 * of the instructions on the same inputs. Each run makes eight requests to the AI provider and stores
 * eight draft answers.
 */
#[Signature('support:draft-set
    {admin : The email of the admin who asks for the draft answers}
    {--model= : The model that writes them. Without it: the model of the draft answers in the configuration}
    {--force : Run in production without a question}')]
#[Description('Write a draft answer for each support request of the draft set, and show the tokens and the time of each.')]
class DraftSetCommand extends Command
{
    use ConfirmableTrait;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = $this->argument('admin');
        $admin = User::query()->where('email', $email)->first();

        if (! $admin?->hasRole(Role::Admin)) {
            $this->error("No admin has the email {$email}.");

            return self::FAILURE;
        }

        $draftSet = SupportRequestSeeder::draftSet();

        if ($draftSet->isEmpty()) {
            $this->error('The database has no support requests. Run the seeder first.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed("This makes {$draftSet->count()} requests to the AI provider.")) {
            return self::FAILURE;
        }

        $rows = [];
        $failed = 0;

        foreach ($draftSet as $index => $supportRequest) {
            $start = microtime(true);

            try {
                $draft = DraftSupportRequestAnswer::make()->handle($admin, $supportRequest, $this->option('model'));
            } catch (AiProviderUnavailableException|AiProviderTimeoutException $exception) {
                $rows[] = [$index + 1, '', '', '', '', $exception->getMessage()];
                $failed++;

                continue;
            }

            $rows[] = [
                $index + 1,
                $draft->id,
                $draft->model,
                $draft->input_tokens,
                $draft->output_tokens,
                number_format(microtime(true) - $start, 1),
                $draft->is_complete ? 'yes' : 'NO',
            ];
        }

        $this->table(['#', 'Draft', 'Model', 'Input tokens', 'Output tokens', 'Seconds', 'Complete'], $rows);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
