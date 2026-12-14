<?php

namespace Modules\Support\Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Support\Actions\TriageSupportRequest;
use Modules\Support\Actions\WriteTriage;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use Modules\Users\Enums\Channel;
use Modules\Users\Enums\Role;
use Modules\Users\Models\User;
use Modules\Users\Tests\Support\CreatesUsersWithRoles;
use Modules\Users\Tests\Support\StartsNextRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SupportRequestsControllerTest extends TestCase
{
    use CreatesUsersWithRoles,
        RefreshDatabase,
        StartsNextRequest;

    #[Test]
    public function an_admin_lists_the_support_requests_each_with_its_current_triage(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($supportRequest)->create();
        $triage = SupportRequestTriage::factory()->for($supportRequest)->safetyReport()->create();

        $this->list()
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertExactJson([
                'data' => [[
                    'id' => $supportRequest->id,
                    'user_id' => $supportRequest->user_id,
                    'channel' => 'user-app',
                    'trip_id' => null,
                    'body' => $supportRequest->body,
                    'created_at' => $supportRequest->created_at?->toIso8601String(),
                    'triage' => ['data' => [
                        'id' => $triage->id,
                        'support_request_id' => $supportRequest->id,
                        'status' => 'completed',
                        'failure_reason' => null,
                        'category' => 'safety',
                        'priority' => 'urgent',
                        'language' => 'en',
                        'summary' => 'Rider reports that the driver used his phone and did not stop at a red light.',
                        'is_safety_report' => true,
                        'amounts' => [],
                        'model' => 'claude-sonnet-5-5',
                        'attempts' => 1,
                        'usage' => ['input_tokens' => 2335, 'output_tokens' => 146],
                        'instructions_version' => 'a1b2c3d4',
                        'created_at' => $triage->created_at?->toIso8601String(),
                    ]],
                ]],
                'meta' => ['pagination' => [
                    'total' => 1,
                    'count' => 1,
                    'per_page' => 20,
                    'current_page' => 1,
                    'total_pages' => 1,
                    'links' => [],
                ]],
            ]);
    }

    #[Test]
    public function the_support_requests_that_a_human_must_read_are_first_then_the_most_urgent(): void
    {
        $normal = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Normal]);
        $withoutTriage = SupportRequest::factory()->create();
        $safetyReport = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($safetyReport)->safetyReport()->create();
        $failed = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($failed)->failed()->create();
        $high = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::High]);
        $low = $this->supportRequestWithTriage(['priority' => SupportRequestPriority::Low]);

        $response = $this->list()->assertOk();

        $this->assertSame(
            [$withoutTriage->id, $failed->id, $safetyReport->id, $high->id, $normal->id, $low->id],
            $response->json('data.*.id'),
        );
        $response
            ->assertJsonPath('data.0.triage.data', [])
            ->assertJsonPath('data.1.triage.data.status', 'failed')
            ->assertJsonPath('data.2.triage.data.is_safety_report', true);
    }

    #[Test]
    public function a_failed_triage_has_its_reason_and_null_in_each_field_of_the_model(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        $triage = SupportRequestTriage::factory()->for($supportRequest)->failed()->create();

        $this->list()
            ->assertOk()
            ->assertJsonPath('data.0.triage.data', [
                'id' => $triage->id,
                'support_request_id' => $supportRequest->id,
                'status' => 'failed',
                'failure_reason' => 'not_valid',
                'category' => null,
                'priority' => null,
                'language' => null,
                'summary' => null,
                'is_safety_report' => null,
                'amounts' => null,
                'model' => 'claude-sonnet-5-5',
                'attempts' => 2,
                'usage' => ['input_tokens' => 4670, 'output_tokens' => 292],
                'instructions_version' => 'a1b2c3d4',
                'created_at' => $triage->created_at?->toIso8601String(),
            ]);
    }

    #[Test]
    public function the_filters_give_only_the_support_requests_whose_current_triage_has_the_value(): void
    {
        $refund = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund, 'priority' => SupportRequestPriority::Normal]);
        $highRefund = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Refund, 'priority' => SupportRequestPriority::High]);
        $highPayment = $this->supportRequestWithTriage(['category' => SupportRequestCategory::Payment, 'priority' => SupportRequestPriority::High]);
        SupportRequest::factory()->create();

        $this->assertSame([$highRefund->id, $refund->id], $this->list(['category' => 'refund'])->assertOk()->json('data.*.id'));
        $this->assertSame([$highRefund->id, $highPayment->id], $this->list(['priority' => 'high'])->assertOk()->json('data.*.id'));
        $this->list(['category' => 'refund', 'priority' => 'high'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $highRefund->id)
            ->assertJsonPath('meta.pagination.total', 1);
        $this->list(['category' => 'safety'])->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * @param  array<string, string>  $filter
     */
    #[Test]
    #[TestWith([['category' => 'refunds'], 'category'])]
    #[TestWith([['priority' => 'critical'], 'priority'])]
    public function a_filter_value_that_is_not_a_case_gives_422_and_not_an_empty_list(array $filter, string $key): void
    {
        $this->supportRequestWithTriage();

        $this->list($filter)->assertUnprocessable()->assertJsonValidationErrors([$key]);
    }

    #[Test]
    public function the_list_shows_20_support_requests_for_each_page_in_one_sequence(): void
    {
        $supportRequests = SupportRequest::factory()->count(21)->create();
        $supportRequests->each(fn (SupportRequest $supportRequest) => SupportRequestTriage::factory()->for($supportRequest)->create());
        $urgent = $supportRequests->last();
        SupportRequestTriage::factory()->for($urgent)->safetyReport()->create();

        $this->list()
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.id', $urgent->id)
            ->assertJsonPath('meta.pagination.total', 21)
            ->assertJsonPath('meta.pagination.per_page', 20)
            ->assertJsonPath('meta.pagination.total_pages', 2);

        $this->list(['page' => 2])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $supportRequests[19]->id)
            ->assertJsonPath('meta.pagination.current_page', 2);
    }

    #[Test]
    public function the_list_runs_the_same_number_of_queries_for_one_support_request_and_for_six(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        $this->supportRequestWithTriage();

        $queriesForOne = $this->countQueries(fn () => $this->list(user: $admin)->assertJsonCount(1, 'data'));

        foreach (range(1, 5) as $number) {
            $this->supportRequestWithTriage();
        }

        $queriesForSix = $this->countQueries(fn () => $this->list(user: $admin)->assertJsonCount(6, 'data'));

        $this->assertSame($queriesForOne, $queriesForSix);
    }

    #[Test]
    public function the_list_makes_no_request_to_the_ai_provider(): void
    {
        TriageSupportRequest::mock()->shouldNotReceive('handle');
        WriteTriage::mock()->shouldNotReceive('handle');
        $this->supportRequestWithTriage();
        SupportRequest::factory()->create();

        $this->list()->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function a_guest_is_unauthenticated(): void
    {
        $this->getJson(route('admin.support.requests.index'))->assertUnauthorized();
    }

    #[Test]
    #[TestWith([Channel::UserApp, Role::Rider])]
    #[TestWith([Channel::UserApp, Role::Admin])]
    #[TestWith([Channel::DriverApp, Role::Driver])]
    #[TestWith([Channel::AdminPanel, Role::Rider])]
    #[TestWith([Channel::AdminPanel, Role::Driver])]
    public function only_an_admin_with_an_admin_panel_token_lists_the_support_requests(Channel $channel, Role $role): void
    {
        $this->supportRequestWithTriage();

        $this->list(user: $this->userWithRole($role), channel: $channel)->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $triage
     */
    private function supportRequestWithTriage(array $triage = []): SupportRequest
    {
        $supportRequest = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($supportRequest)->create($triage);

        return $supportRequest;
    }

    /**
     * Each call uses a new token, as a new client does.
     *
     * @param  array<string, mixed>  $query
     * @return TestResponse<Response>
     */
    private function list(array $query = [], ?User $user = null, Channel $channel = Channel::AdminPanel): TestResponse
    {
        $this->startNextRequest();

        return $this->withToken($this->tokenFor($user ?? $this->userWithRole(Role::Admin), $channel))
            ->getJson(route('admin.support.requests.index', $query));
    }

    private function countQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
