<?php

namespace Modules\Support\Tests\Unit\Listeners;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Modules\Support\Agents\SupportAgent;
use Modules\Support\Agents\SupportRequestTriageAgent;
use Modules\Support\Listeners\RecordStepTokenUsage;
use Modules\Support\Models\QuestionTokenUsage;
use Modules\Support\Tests\Support\MakesTriages;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RecordStepTokenUsageTest extends TestCase
{
    use MakesTriages,
        RefreshDatabase;

    #[Test]
    public function it_listens_to_the_end_of_each_step(): void
    {
        Event::fake();

        Event::assertListening(StepCompleted::class, RecordStepTokenUsage::class);
    }

    #[Test]
    public function a_step_of_an_agent_that_names_a_token_user_counts_in_the_budget_of_that_user(): void
    {
        $user = User::factory()->create();
        $agent = (new SupportAgent($user))->countsTokensFor($user);

        $this->listener()->handle($this->stepCompleted($agent, 4576, 258));
        $this->listener()->handle($this->stepCompleted($agent, 20112, 97, step: 1));

        $usage = QuestionTokenUsage::query()->sole();
        $this->assertSame($user->id, $usage->user_id);
        $this->assertSame(24688, $usage->input_tokens);
        $this->assertSame(355, $usage->output_tokens);
    }

    #[Test]
    public function the_token_user_can_be_a_different_user_from_the_user_of_the_tools(): void
    {
        [$writer, $payer] = User::factory()->count(2)->create();

        $this->listener()->handle($this->stepCompleted((new SupportAgent($writer))->countsTokensFor($payer), 4576, 258));

        $this->assertSame(0, QuestionTokenUsage::usedToday($writer));
        $this->assertSame(4834, QuestionTokenUsage::usedToday($payer));
    }

    #[Test]
    public function a_step_of_an_agent_without_a_token_user_counts_for_nobody(): void
    {
        $user = User::factory()->create();

        $this->listener()->handle($this->stepCompleted(new SupportAgent($user), 4576, 258));

        $this->assertSame(0, QuestionTokenUsage::query()->count());
    }

    #[Test]
    public function a_step_of_a_different_agent_counts_for_nobody(): void
    {
        $this->listener()->handle($this->stepCompleted(new SupportRequestTriageAgent, 1900, 140));

        $this->assertSame(0, QuestionTokenUsage::query()->count());
    }

    #[Test]
    public function a_real_run_of_the_triage_agent_counts_for_nobody(): void
    {
        SupportRequestTriageAgent::fake([$this->triageAnswer()]);

        (new SupportRequestTriageAgent)->prompt('I was charged two times for one trip.');

        $this->assertSame(0, QuestionTokenUsage::query()->count());
    }

    #[Test]
    public function a_token_read_from_the_prompt_cache_and_a_token_written_to_it_count_at_their_price(): void
    {
        $user = User::factory()->create();
        $agent = (new SupportAgent($user))->countsTokensFor($user);

        // 2 uncached tokens, 4,954 read at 0.05 of the input price (247.7), and 959 written at 1.25 (1,198.75).
        $this->listener()->handle($this->stepCompleted($agent, 5915, 122, cacheRead: 4954, cacheWrite: 959));

        $usage = QuestionTokenUsage::query()->sole();
        $this->assertSame(1449, $usage->input_tokens);
        $this->assertSame(122, $usage->output_tokens);
    }

    #[Test]
    public function a_model_without_a_price_counts_each_input_token_as_one(): void
    {
        $user = User::factory()->create();
        $agent = (new SupportAgent($user))->countsTokensFor($user);

        $this->listener()->handle($this->stepCompleted($agent, 5915, 122, cacheRead: 4954, cacheWrite: 959, model: 'claude-opus-4-1'));

        $this->assertSame(5915, QuestionTokenUsage::query()->sole()->input_tokens);
    }

    private function listener(): RecordStepTokenUsage
    {
        return app(RecordStepTokenUsage::class);
    }

    private function stepCompleted(Agent $agent, int $inputTokens, int $outputTokens, int $step = 0, ?int $cacheRead = null, ?int $cacheWrite = null, string $model = 'claude-sonnet-5-5'): StepCompleted
    {
        $meta = new Meta('anthropic', 'claude-sonnet-5-5');

        return new StepCompleted(
            'invocation-1',
            $step,
            $agent,
            $this->createStub(TextProvider::class),
            $model,
            false,
            new StepResponse('', [], FinishReason::ToolCalls, new TextUsage($inputTokens, $outputTokens, $cacheRead, $cacheWrite), $meta),
            1200.0,
        );
    }
}
