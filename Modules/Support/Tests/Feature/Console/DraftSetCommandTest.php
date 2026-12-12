<?php

namespace Modules\Support\Tests\Feature\Console;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Modules\Support\Actions\DraftSupportRequestAnswer;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestDraft;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DraftSetCommandTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase;

    #[Test]
    public function it_asks_for_one_draft_answer_for_each_support_request_of_the_draft_set_with_the_given_model(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        $supportRequests = SupportRequest::factory()->count(9)->create();
        $asked = [];
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')
            ->times(8)
            ->andReturnUsing(function (User $asker, SupportRequest $supportRequest, ?string $model) use ($admin, &$asked): SupportRequestDraft {
                $this->assertTrue($asker->is($admin));
                $asked[] = $supportRequest->id;

                return SupportRequestDraft::factory()->for($supportRequest)->for($asker, 'admin')->create([
                    'model' => (string) $model,
                    'input_tokens' => 2664,
                    'output_tokens' => 590,
                ]);
            });

        $this->draftSet(['admin' => $admin->email, '--model' => 'claude-haiku-5-5'])
            ->expectsOutputToContain('claude-haiku-5-5')
            ->assertSuccessful();

        $this->assertSame($supportRequests->take(8)->modelKeys(), $asked);
    }

    #[Test]
    public function without_the_option_it_names_no_model(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        $supportRequest = SupportRequest::factory()->create();
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')
            ->once()
            ->withArgs(fn (User $asker, SupportRequest $request, ?string $model): bool => $model === null)
            ->andReturn(SupportRequestDraft::factory()->for($supportRequest)->for($admin, 'admin')->create());

        $this->draftSet(['admin' => $admin->email])->assertSuccessful();
    }

    #[Test]
    public function an_email_that_is_not_the_email_of_an_admin_fails_and_makes_no_request(): void
    {
        $rider = $this->userWithRole(Role::Rider);
        SupportRequest::factory()->create();
        DraftSupportRequestAnswer::mock()->shouldNotReceive('handle');

        $this->draftSet(['admin' => $rider->email])
            ->expectsOutputToContain("No admin has the email {$rider->email}.")
            ->assertFailed();
    }

    #[Test]
    public function a_request_that_fails_does_not_stop_the_run_and_the_command_fails_at_the_end(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        [$first, $second] = SupportRequest::factory()->count(2)->create()->all();
        DraftSupportRequestAnswer::mock()->shouldReceive('handle')
            ->twice()
            ->andReturnUsing(fn (User $asker, SupportRequest $supportRequest): SupportRequestDraft => $supportRequest->is($first)
                ? throw new AiProviderUnavailableException(new Exception('Overloaded.'))
                : SupportRequestDraft::factory()->for($second)->for($asker, 'admin')->create());

        $this->draftSet(['admin' => $admin->email])->assertFailed();
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function draftSet(array $parameters): PendingCommand
    {
        $command = $this->artisan('support:draft-set', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
