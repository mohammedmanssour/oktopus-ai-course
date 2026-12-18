<?php

namespace Modules\Support\Tests\Unit\Agents;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\ObjectSchema;
use Modules\Ai\Middleware\InspectContext;
use Modules\Ai\Models\ContextStep;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Enums\AmountLabel;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Prompts\UserText;
use Modules\Support\Tests\Support\MakesTriages;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestTriageAgentTest extends TestCase
{
    use MakesTriages,
        RefreshDatabase;

    #[Test]
    public function its_instructions_come_from_the_file_of_the_module(): void
    {
        $instructions = (new SupportRequestTriageAgent)->instructions();

        $this->assertNotSame('', $instructions);
        $this->assertSame(
            trim((string) file_get_contents(module_path('Support', SupportRequestTriageAgent::InstructionsPath))),
            $instructions,
        );
    }

    #[Test]
    public function its_instructions_name_the_tags_that_the_prompt_uses(): void
    {
        $instructions = (new SupportRequestTriageAgent)->instructions();

        $this->assertStringContainsString(UserText::OpeningTag, $instructions);
        $this->assertStringContainsString(UserText::ClosingTag, $instructions);
    }

    #[Test]
    public function its_instructions_give_the_meaning_of_each_category_and_each_priority(): void
    {
        $instructions = (new SupportRequestTriageAgent)->instructions();

        foreach ([...SupportRequestCategory::cases(), ...SupportRequestPriority::cases()] as $case) {
            $this->assertStringContainsString("- `{$case->value}`: ", $instructions);
        }
    }

    #[Test]
    public function every_field_of_the_schema_is_required_and_has_a_description(): void
    {
        $schema = $this->schema();
        $amount = $schema['properties']['amounts']['items'];

        $this->assertSame(['category', 'priority', 'language', 'summary', 'is_safety_report', 'amounts'], $schema['required']);
        $this->assertSame(['value', 'currency', 'label'], $amount['required']);

        foreach ([...$schema['properties'], ...$amount['properties']] as $name => $field) {
            $this->assertNotEmpty($field['description'] ?? null, "The field {$name} has no description.");
        }
    }

    #[Test]
    public function the_permitted_values_of_the_schema_are_the_cases_of_the_enums(): void
    {
        $fields = $this->schema()['properties'];

        $this->assertSame(array_column(SupportRequestCategory::cases(), 'value'), $fields['category']['enum']);
        $this->assertSame(array_column(SupportRequestPriority::cases(), 'value'), $fields['priority']['enum']);
        $this->assertSame(array_column(AmountLabel::cases(), 'value'), $fields['amounts']['items']['properties']['label']['enum']);
    }

    #[Test]
    public function the_schema_states_the_limits_and_lets_the_currency_be_null(): void
    {
        $fields = $this->schema()['properties'];
        $amount = $fields['amounts']['items']['properties'];

        $this->assertSame(SupportRequestTriageAgent::MaxSummaryLength, $fields['summary']['maxLength']);
        $this->assertSame('^[a-z]{2}$', $fields['language']['pattern']);
        $this->assertSame(1, $amount['value']['minimum']);
        $this->assertSame('^[A-Z]{3}$', $amount['currency']['pattern']);
        $this->assertSame(['string', 'null'], $amount['currency']['type']);
    }

    #[Test]
    public function the_validation_rules_have_each_field_of_the_schema_and_each_limit(): void
    {
        $rules = (new SupportRequestTriageAgent)->validationRules();

        $this->assertSame([
            'category', 'priority', 'language', 'summary', 'is_safety_report', 'amounts',
            'amounts.*', 'amounts.*.value', 'amounts.*.currency', 'amounts.*.label',
        ], array_keys($rules));
        $this->assertContains('max:'.SupportRequestTriageAgent::MaxSummaryLength, $rules['summary']);
        $this->assertContains('regex:/^[a-z]{2}$/u', $rules['language']);
        $this->assertContains('min:1', $rules['amounts.*.value']);
        $this->assertContains('regex:/^[A-Z]{3}$/u', $rules['amounts.*.currency']);
    }

    #[Test]
    public function the_rules_accept_an_empty_list_of_amounts_that_the_schema_permits(): void
    {
        $this->assertSame(['present', 'list'], (new SupportRequestTriageAgent)->validationRules()['amounts']);
    }

    #[Test]
    public function the_version_covers_the_instructions_and_the_schema(): void
    {
        $agent = new SupportRequestTriageAgent;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $agent->instructionsVersion());
        $this->assertNotSame(substr(hash('sha256', $agent->instructions()), 0, 8), $agent->instructionsVersion());
    }

    #[Test]
    public function the_context_inspector_records_its_one_step_with_the_output_schema_and_no_tool(): void
    {
        $this->assertEquals([new InspectContext(SupportRequestTriageAgent::class)], (new SupportRequestTriageAgent)->middleware());

        config(['inspector.enabled' => true]);
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        (new SupportRequestTriageAgent)->prompt('I was charged two times for one trip.');

        $step = ContextStep::query()->sole();
        $this->assertSame(SupportRequestTriageAgent::class, $step->agent);
        $this->assertNull($step->user_id);
        $this->assertSame([], $step->tools_offered);
        $this->assertSame(0, $step->sizes['tool_definitions']);
        $this->assertGreaterThan(1000, $step->sizes['output_schema']);
    }

    /**
     * The schema as the SDK builds it, before it changes it for one AI provider.
     *
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return (new ObjectSchema((new SupportRequestTriageAgent)->schema(new JsonSchemaTypeFactory)))->toSchema();
    }
}
