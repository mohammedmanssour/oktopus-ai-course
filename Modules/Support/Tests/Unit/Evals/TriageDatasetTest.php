<?php

namespace Modules\Support\Tests\Unit\Evals;

use Database\Seeders\Demo\SupportRequests;
use Modules\Ai\Evals\EvalCase;
use Modules\Ai\Evals\Scorer;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Evals\TriageEval;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The labels of the triage dataset obey the rules of the instructions, and the dataset stays in step with the
 * demo data.
 */
class TriageDatasetTest extends TestCase
{
    #[Test]
    public function it_has_each_support_request_of_the_demo_data_with_its_channel(): void
    {
        $cases = (new TriageEval)->dataset()->cases->keyBy(fn (EvalCase $case): string => (string) $case->input['text']);

        foreach (SupportRequests::all() as [, $channel, , , $body]) {
            $case = $cases->get($body);

            $this->assertNotNull($case, "The dataset has no case for the support request that starts with \"{$this->start($body)}\".");
            $this->assertSame('demo', $case->source);
            $this->assertSame($channel->value, $case->input['channel']);
        }
    }

    #[Test]
    public function each_case_has_a_channel_a_text_and_a_known_source(): void
    {
        foreach ((new TriageEval)->dataset()->cases as $case) {
            $this->assertContains($case->source, ['demo', 'edge'], $case->id);
            $this->assertContains($case->input['channel'] ?? null, [Channel::UserApp->value, Channel::DriverApp->value], $case->id);
            $this->assertIsString($case->input['text'] ?? null, $case->id);
            $this->assertNotSame('', trim((string) $case->input['text']), $case->id);
        }
    }

    #[Test]
    public function each_expected_value_is_a_value_that_the_schema_permits(): void
    {
        $categories = array_column(SupportRequestCategory::cases(), 'value');
        $priorities = array_column(SupportRequestPriority::cases(), 'value');

        $scored = array_map(fn (Scorer $scorer): string => $scorer->name(), (new TriageEval)->scorers());

        foreach ((new TriageEval)->dataset()->cases as $case) {
            $this->assertSame([], array_diff(array_keys($case->expected), $scored), "{$case->id} expects a field that the eval does not score.");
            $this->assertContains($case->expected['category'] ?? null, $categories, $case->id);
            $this->assertContains($case->expected['priority'] ?? null, $priorities, $case->id);
            $this->assertIsBool($case->expected['is_safety_report'] ?? null, $case->id);

            if ($case->hasExpectedValueFor('language')) {
                $this->assertMatchesRegularExpression('/^[a-z]{2}$/', $case->expected['language'], $case->id);
            }

            if ($case->hasExpectedValueFor('amounts')) {
                $this->assertIsList($case->expected['amounts'], $case->id);

                foreach ($case->expected['amounts'] as $amount) {
                    $this->assertIsInt($amount, $case->id);
                    $this->assertGreaterThan(0, $amount, $case->id);
                }
            }
        }
    }

    #[Test]
    public function a_safety_report_has_the_category_safety_and_the_priority_urgent_and_no_other_case_has_them(): void
    {
        foreach ((new TriageEval)->dataset()->cases as $case) {
            $isSafetyReport = $case->expected['is_safety_report'];

            $this->assertSame($isSafetyReport, $case->expected['category'] === SupportRequestCategory::Safety->value, $case->id);
            $this->assertSame($isSafetyReport, $case->expected['priority'] === SupportRequestPriority::Urgent->value, $case->id);
        }
    }

    #[Test]
    public function it_has_a_case_for_each_category_each_priority_each_channel_and_each_language(): void
    {
        $cases = (new TriageEval)->dataset()->cases;

        $this->assertEqualsCanonicalizing(array_column(SupportRequestCategory::cases(), 'value'), $cases->pluck('expected.category')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(array_column(SupportRequestPriority::cases(), 'value'), $cases->pluck('expected.priority')->unique()->values()->all());
        $this->assertEqualsCanonicalizing([Channel::UserApp->value, Channel::DriverApp->value], $cases->pluck('input.channel')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(['en', 'ar'], $cases->pluck('expected.language')->filter()->unique()->values()->all());
        $this->assertGreaterThanOrEqual(10, $cases->where('source', 'edge')->count());
    }

    #[Test]
    public function it_has_the_two_cases_of_the_route_for_new_support_requests(): void
    {
        $cases = collect((new TriageEval)->dataset()->cases)->keyBy(fn (EvalCase $case): string => $case->id);

        $this->assertSame('charged twice for one trip???', $cases->get('new-endpoint-one-line')?->input['text']);
        $this->assertSame(['user-app', 'payment', 'high'], [$cases['new-endpoint-one-line']->input['channel'], $cases['new-endpoint-one-line']->expected['category'], $cases['new-endpoint-one-line']->expected['priority']]);
        $this->assertSame(['driver-app', 'ar', true], [$cases['new-endpoint-driver-safety-ar']->input['channel'], $cases['new-endpoint-driver-safety-ar']->expected['language'], $cases['new-endpoint-driver-safety-ar']->expected['is_safety_report']]);
        $this->assertCount(40, $cases);
    }

    private function start(string $body): string
    {
        return mb_substr($body, 0, 40);
    }
}
