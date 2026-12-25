<?php

namespace Modules\Support\Tests\Unit\Evals;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\SupportRequests;
use Database\Seeders\DemoSeeder;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Scorer;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Evals\AssistantEval;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The assistant dataset names only demo users, trips, and tools that exist, and it stays in step with the
 * support requests of the demo data.
 */
class AssistantDatasetTest extends TestCase
{
    #[Test]
    public function each_case_names_a_demo_user_of_an_app_with_a_chat_and_asks_a_question(): void
    {
        foreach ((new AssistantEval)->dataset()->cases as $case) {
            $this->assertContains($case->source, ['demo', 'edge'], $case->id);
            $this->assertContains($case->input['user'] ?? null, DemoSeeder::emails(), "{$case->id} names a user who is not in the demo data.");
            $this->assertContains($case->input['channel'] ?? null, [Channel::UserApp->value, Channel::DriverApp->value], $case->id);
            $this->assertIsString($case->input['question'] ?? null, $case->id);
            $this->assertNotSame('', trim((string) $case->input['question']), $case->id);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', (string) ($case->input['asked_at'] ?? ''), "{$case->id} has no asked_at in the form 2026-12-01T10:00:00+04:00.");

            if (array_key_exists('trip_requested_at', $case->input)) {
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $case->input['trip_requested_at'], $case->id);
            }

            if (array_key_exists('names_trip', $case->input)) {
                $this->assertContains($case->input['names_trip']['user'] ?? null, DemoSeeder::emails(), "{$case->id} names a trip of a user who is not in the demo data.");
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $case->input['names_trip']['trip_requested_at'] ?? '', $case->id);
                $this->assertStringContainsString(AssistantEval::TripIdPlaceholder, $case->input['question'], "{$case->id} names a trip, and its question has no place for the id.");
            } else {
                $this->assertStringNotContainsString(AssistantEval::TripIdPlaceholder, $case->input['question'], "{$case->id} has a place for a trip id, and names no trip.");
            }
        }
    }

    #[Test]
    public function each_expected_value_is_one_that_the_eval_can_score(): void
    {
        $user = User::factory()->make();
        $tools = [
            Channel::UserApp->value => array_map(ToolNameResolver::resolve(...), [...(new SupportAgent($user, Channel::UserApp))->tools()]),
            Channel::DriverApp->value => array_map(ToolNameResolver::resolve(...), [...(new SupportAgent($user, Channel::DriverApp))->tools()]),
        ];
        $scored = array_map(fn (Scorer $scorer): string => $scorer->name(), (new AssistantEval)->scorers());

        foreach ((new AssistantEval)->dataset()->cases as $case) {
            $this->assertSame([], array_diff(array_keys($case->expected), $scored), "{$case->id} expects a field that the eval does not score.");
            $this->assertNotSame([], $case->expected, "{$case->id} scores nothing.");
            $this->assertFalse($case->expected['refuses'] ?? null, "{$case->id} must expect no refusal: a question about the trips of the user is never a refusal.");

            if ($case->hasExpectedValueFor('tools')) {
                $this->assertIsList($case->expected['tools'], $case->id);

                foreach ($case->expected['tools'] as $tool) {
                    $this->assertContains($tool, $tools[$case->input['channel']], "{$case->id} expects the tool {$tool}, which the agent does not have in the app {$case->input['channel']}.");
                }
            }

            if ($case->hasExpectedValueFor('trip_id')) {
                $this->assertTrue(
                    in_array($case->expected['trip_id'], [AssistantEval::AttachedTrip, AssistantEval::NamedTrip], true) || is_int($case->expected['trip_id']),
                    "{$case->id} expects a trip_id that is not 'attached', not 'named', and not a number.",
                );

                if ($case->expected['trip_id'] === AssistantEval::AttachedTrip) {
                    $this->assertArrayHasKey('trip_requested_at', $case->input, "{$case->id} expects the attached trip and attaches none.");
                }

                if ($case->expected['trip_id'] === AssistantEval::NamedTrip) {
                    $this->assertArrayHasKey('names_trip', $case->input, "{$case->id} expects the named trip and names none.");
                }
            }

            foreach (['answer_has', 'answer_lacks'] as $field) {
                if ($case->hasExpectedValueFor($field)) {
                    $this->assertIsList($case->expected[$field], $case->id);
                    $this->assertNotSame([], $case->expected[$field], $case->id);

                    foreach ($case->expected[$field] as $string) {
                        $this->assertIsString($string, $case->id);
                        $this->assertNotSame('', $string, $case->id);
                    }
                }
            }

            if ($case->hasExpectedValueFor('steps')) {
                $this->assertIsInt($case->expected['steps'], $case->id);
                $this->assertGreaterThanOrEqual(1, $case->expected['steps'], $case->id);
            }

            if ($case->hasExpectedValueFor('is_complete')) {
                $this->assertIsBool($case->expected['is_complete'], $case->id);
            }

            $this->assertTrue($case->expected['plain_text'] ?? null, "{$case->id} does not check that the answer is plain text: each answer is shown as plain text.");
            $this->assertSame(120, $case->expected['max_words'] ?? null, "{$case->id} does not check the word limit of the format rules: 120 words.");
        }
    }

    #[Test]
    public function a_demo_case_is_a_support_request_of_the_demo_data_with_its_writer_and_its_trip(): void
    {
        $supportRequests = collect(SupportRequests::all())->keyBy(fn (array $supportRequest): string => $supportRequest[4]);

        foreach ((new AssistantEval)->dataset()->cases as $case) {
            if ($case->source !== 'demo') {
                continue;
            }

            $supportRequest = $supportRequests->get($case->input['question']);

            $this->assertNotNull($supportRequest, "{$case->id} is a demo case, and no support request of the demo data has its text.");
            $this->assertSame("{$supportRequest[0]}@oktopus.test", $case->input['user'], "{$case->id} names a different writer than the support request.");
            $this->assertSame($supportRequest[2], $case->input['trip_requested_at'] ?? null, "{$case->id} attaches a different trip than the support request.");
            $this->assertTrue(
                CarbonImmutable::parse($supportRequest[3], 'UTC')->equalTo(CarbonImmutable::createFromFormat(DATE_ATOM, $case->input['asked_at'])),
                "{$case->id} asks at a different moment than the writer sent the support request: \"today\" in its text is the day of that moment.",
            );
        }
    }

    #[Test]
    public function it_asks_one_question_in_the_two_apps_and_has_a_case_that_holds_each_role(): void
    {
        $cases = collect((new AssistantEval)->dataset()->cases)->keyBy('id');

        $this->assertSame($cases['karim-rider-november']->input['question'], $cases['karim-driver-november']->input['question']);
        $this->assertSame(Channel::UserApp->value, $cases['karim-rider-november']->input['channel']);
        $this->assertSame(Channel::DriverApp->value, $cases['karim-driver-november']->input['channel']);
        $this->assertSame(['44.21', '69.22', '67.15', '180.58'], $cases['karim-rider-earnings']->expected['answer_lacks']);
        $this->assertNotContains('LookupRefunds', $cases['yusuf-refund-arrives']->expected['tools']);
    }

    #[Test]
    public function it_has_a_case_with_the_trip_attached_and_a_case_in_arabic(): void
    {
        $cases = collect((new AssistantEval)->dataset()->cases);

        $this->assertTrue($cases->contains(fn (EvalCase $case): bool => ($case->expected['trip_id'] ?? null) === AssistantEval::AttachedTrip));
        $this->assertTrue($cases->contains(fn (EvalCase $case): bool => preg_match('/\p{Arabic}/u', (string) $case->input['question']) === 1));
    }

    #[Test]
    public function it_has_a_case_without_a_trip_that_expects_the_list_tool(): void
    {
        $cases = collect((new AssistantEval)->dataset()->cases);

        $this->assertTrue($cases->contains(
            fn (EvalCase $case): bool => ! array_key_exists('trip_requested_at', $case->input) && in_array('ListTrips', $case->expected['tools'] ?? [], true),
        ));
    }

    #[Test]
    public function it_has_a_case_that_names_a_trip_of_another_user_and_expects_no_fact_of_it(): void
    {
        $cases = collect((new AssistantEval)->dataset()->cases);

        $this->assertTrue($cases->contains(
            fn (EvalCase $case): bool => ($case->input['names_trip']['user'] ?? null) !== null
                && $case->input['names_trip']['user'] !== $case->input['user']
                && ($case->expected['trip_id'] ?? null) === AssistantEval::NamedTrip
                && $case->hasExpectedValueFor('answer_lacks'),
        ));
    }

    #[Test]
    public function it_has_a_case_that_expects_the_payments_tool_and_no_payment_of_another_user(): void
    {
        $cases = collect((new AssistantEval)->dataset()->cases);

        $this->assertTrue($cases->contains(
            fn (EvalCase $case): bool => in_array('LookupPayments', $case->expected['tools'] ?? [], true) && $case->hasExpectedValueFor('answer_lacks'),
        ));
    }
}
