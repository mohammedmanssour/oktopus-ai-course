<?php

namespace Modules\Support\Tests\Feature\Console;

use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Testing\PendingCommand;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Enums\TriageFailureReason;
use Modules\Support\Enums\TriageStatus;
use Modules\Support\Exceptions\AiProviderTimeoutException;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TriageCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_writes_a_triage_for_each_support_request_that_has_none_in_the_sequence_of_their_ids(): void
    {
        $first = SupportRequest::factory()->create();
        $withTriage = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($withTriage)->create();
        $second = SupportRequest::factory()->create();
        $asked = $this->triageWritesARow();

        $this->triage()
            ->expectsOutputToContain('Triages: 2. Completed: 2 (0 after a retry). Failed: 0. Provider errors: 0.')
            ->assertSuccessful();

        $this->assertSame([$first->id, $second->id], $asked->all());
        $this->assertSame(1, $withTriage->triages()->count());
    }

    #[Test]
    public function it_shows_the_tokens_and_the_number_of_triages_of_each_priority_by_rank(): void
    {
        SupportRequest::factory()->count(3)->create();
        $this->triageWritesARow([
            ['priority' => SupportRequestPriority::Normal],
            ['priority' => SupportRequestPriority::Urgent, 'is_safety_report' => true],
            ['priority' => SupportRequestPriority::Normal],
        ]);

        $this->triage()
            ->expectsOutputToContain('Input tokens: 7,005. Output tokens: 438.')
            ->expectsOutputToContain('urgent: 1, high: 0, normal: 2, low: 0')
            ->assertSuccessful();
    }

    #[Test]
    public function without_the_option_it_names_no_model_and_with_it_the_model_of_the_option(): void
    {
        SupportRequest::factory()->create();
        $models = [];
        TriageSupportRequest::mock()->shouldReceive('handle')
            ->twice()
            ->andReturnUsing(function (SupportRequest $supportRequest, ?string $model) use (&$models): SupportRequestTriage {
                $models[] = $model;

                return SupportRequestTriage::factory()->make(['support_request_id' => $supportRequest->id]);
            });

        $this->triage()->assertSuccessful();
        $this->triage(['--model' => 'claude-haiku-5-5'])->assertSuccessful();

        $this->assertSame([null, 'claude-haiku-5-5'], $models);
    }

    #[Test]
    public function the_limit_stops_the_run_after_that_number_of_support_requests(): void
    {
        $supportRequests = SupportRequest::factory()->count(3)->create();
        $asked = $this->triageWritesARow();

        $this->triage(['--limit' => '2'])
            ->expectsOutputToContain('Triages: 2. Completed: 2 (0 after a retry). Failed: 0. Provider errors: 0.')
            ->assertSuccessful();

        $this->assertSame($supportRequests->take(2)->modelKeys(), $asked->all());
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['ten'])]
    #[TestWith(['1.5'])]
    public function a_limit_that_is_not_a_number_above_zero_fails_and_makes_no_request(string $limit): void
    {
        SupportRequest::factory()->create();
        TriageSupportRequest::mock()->shouldNotReceive('handle');

        $this->triage(['--limit' => $limit])
            ->expectsOutputToContain('The limit must be a number above zero.')
            ->assertFailed();
    }

    #[Test]
    public function an_error_of_the_ai_provider_does_not_stop_the_run_and_the_command_fails_at_the_end(): void
    {
        [$first, $second, $third] = SupportRequest::factory()->count(3)->create()->all();
        TriageSupportRequest::mock()->shouldReceive('handle')
            ->times(3)
            ->andReturnUsing(fn (SupportRequest $supportRequest): SupportRequestTriage => match (true) {
                $supportRequest->is($first) => throw new AiProviderUnavailableException(new Exception('Overloaded.')),
                $supportRequest->is($second) => throw new AiProviderTimeoutException(new Exception('cURL error 28')),
                default => SupportRequestTriage::factory()->for($third)->create(),
            });

        $this->triage()
            ->expectsOutputToContain('ERROR: The assistant is unavailable. Try again later.')
            ->expectsOutputToContain('ERROR: The assistant did not answer in time. Try again.')
            ->expectsOutputToContain('Triages: 1. Completed: 1 (0 after a retry). Failed: 0. Provider errors: 2.')
            ->assertFailed();

        $this->assertSame(0, $first->triages()->count());
        $this->assertSame(0, $second->triages()->count());
        $this->assertSame(1, $third->triages()->count());
    }

    #[Test]
    public function it_shows_a_failed_triage_and_a_retry_and_a_second_run_does_not_take_the_failed_one(): void
    {
        [$first, $second] = SupportRequest::factory()->count(2)->create()->all();
        $asked = $this->triageWritesARow([
            ['attempts' => 2, 'input_tokens' => 4670, 'output_tokens' => 1646],
            ['status' => TriageStatus::Failed, 'failure_reason' => TriageFailureReason::NotValid, 'failed_fields' => ['language', 'summary'], 'attempts' => 2, 'category' => null, 'priority' => null, 'language' => null, 'summary' => null, 'is_safety_report' => null, 'amounts' => null, 'input_tokens' => 4670, 'output_tokens' => 292],
        ]);

        $this->triage()
            ->expectsOutputToContain(sprintf('%7d  %-18s  %-8s  %-6s  %5d  %6d  %6d', $first->id, 'fare', 'normal', '', 2, 4670, 1646))
            ->expectsOutputToContain(sprintf('%7d  %-36s  %5d  %6d  %6d', $second->id, 'FAILED: not_valid (language, summary)', 2, 4670, 292))
            ->expectsOutputToContain('Triages: 2. Completed: 1 (1 after a retry). Failed: 1. Provider errors: 0.')
            ->expectsOutputToContain('Input tokens: 9,340. Output tokens: 1,938.')
            ->expectsOutputToContain('urgent: 0, high: 0, normal: 1, low: 0')
            ->assertSuccessful();

        $this->triage()->expectsOutputToContain('Each support request has a triage.')->assertSuccessful();
        $this->assertCount(2, $asked);
    }

    #[Test]
    public function after_an_outage_it_takes_the_support_requests_whose_queued_run_got_no_answer(): void
    {
        $providerError = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->failed()->for($providerError)->create(['failure_reason' => TriageFailureReason::ProviderError]);
        $notValid = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->failed()->for($notValid)->create();
        $asked = $this->triageWritesARow();

        $this->triage()
            ->expectsOutputToContain('Triages: 1. Completed: 1 (0 after a retry). Failed: 0. Provider errors: 0.')
            ->assertSuccessful();

        $this->assertSame([$providerError->id], $asked->all());
        $this->assertSame(TriageStatus::Completed, $providerError->latestTriage?->status);
        $this->triage()->expectsOutputToContain('Each support request has a triage.')->assertSuccessful();
    }

    #[Test]
    public function a_second_run_makes_no_request(): void
    {
        SupportRequest::factory()->count(2)->create();
        $asked = $this->triageWritesARow();

        $this->triage()->assertSuccessful();
        $this->triage()
            ->expectsOutputToContain('Each support request has a triage.')
            ->assertSuccessful();

        $this->assertCount(2, $asked);
    }

    #[Test]
    public function in_production_it_states_the_number_of_requests_and_makes_no_request_without_a_yes(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        SupportRequest::factory()->count(2)->create();
        TriageSupportRequest::mock()->shouldNotReceive('handle');

        $this->triage()
            ->expectsOutputToContain('THIS MAKES 2 REQUESTS TO THE AI PROVIDER.')
            ->expectsOutputToContain('Command cancelled.')
            ->assertFailed();
    }

    #[Test]
    public function in_production_the_force_option_runs_it_without_a_question(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        SupportRequest::factory()->create();
        $asked = $this->triageWritesARow();

        $this->triage(['--force' => true])->assertSuccessful();

        $this->assertCount(1, $asked);
    }

    /**
     * Replaces the action with one that stores a triage from the factory and makes no request to the AI provider.
     * Each call takes the next state of the list. The result holds the ids of the support requests, in the
     * sequence of the calls.
     *
     * @param  list<array<string, mixed>>  $states
     * @return Collection<int, int>
     */
    private function triageWritesARow(array $states = []): Collection
    {
        $asked = collect();
        TriageSupportRequest::mock()->shouldReceive('handle')
            ->andReturnUsing(function (SupportRequest $supportRequest) use ($asked, &$states): SupportRequestTriage {
                $asked->push($supportRequest->id);

                return SupportRequestTriage::factory()->for($supportRequest)->create(array_shift($states) ?? []);
            });

        return $asked;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function triage(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('support:triage', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
