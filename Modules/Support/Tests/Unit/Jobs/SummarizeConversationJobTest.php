<?php

namespace Modules\Support\Tests\Unit\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Modules\Ai\Support\AiQueue;
use Modules\Support\Agents\ConversationSummaryAgent;
use Modules\Support\Exceptions\AiProviderUnavailableException;
use Modules\Support\Jobs\SummarizeConversationJob;
use Modules\Support\Models\ConversationSummary;
use Modules\Support\Models\StoredConversation;
use Modules\Support\Tests\Support\StoresTurns;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SummarizeConversationJobTest extends TestCase
{
    use RefreshDatabase,
        StoresTurns;

    private StoredConversation $stored;

    protected function setUp(): void
    {
        parent::setUp();

        config(['support.conversations.keep_turns' => 1, 'support.conversations.summarize_at' => 0.0]);
        $this->stored = StoredConversation::factory()->create();
        $this->storeTurns($this->stored, 3);
    }

    #[Test]
    public function it_runs_on_the_ai_queue_one_time_for_each_conversation_and_retries_only_an_error_of_the_ai_provider(): void
    {
        $job = new SummarizeConversationJob($this->stored->id);

        $this->assertSame([AiQueue::Connection, AiQueue::Queue, 3, [30, 120]], [$job->connection, $job->queue, $job->tries, $job->backoff()]);
        $this->assertSame($this->stored->id, $job->uniqueId());
    }

    #[Test]
    public function above_the_threshold_it_summarizes_the_old_turns_of_the_stored_history(): void
    {
        ConversationSummaryAgent::fake([['notes' => [], 'wishes' => [], 'open_questions' => [], 'text' => 'The rider asks about the trips.']]);

        SummarizeConversationJob::dispatch($this->stored->id);

        $this->assertSame([2], ConversationSummary::query()->pluck('through_turn')->all());
    }

    #[Test]
    public function below_the_threshold_it_makes_no_request(): void
    {
        config(['support.conversations.summarize_at' => 0.99]);
        ConversationSummaryAgent::fake();

        SummarizeConversationJob::dispatch($this->stored->id);

        ConversationSummaryAgent::assertNeverPrompted();
        $this->assertSame(0, ConversationSummary::query()->count());
    }

    #[Test]
    public function a_deleted_conversation_is_not_summarized(): void
    {
        ConversationSummaryAgent::fake();
        $this->stored->messages()->delete();
        $this->stored->delete();

        SummarizeConversationJob::dispatch($this->stored->id);

        ConversationSummaryAgent::assertNeverPrompted();
    }

    #[Test]
    public function an_error_of_the_ai_provider_goes_back_to_the_queue_and_the_last_failure_is_a_log_line(): void
    {
        ConversationSummaryAgent::fake(fn () => throw ProviderOverloadedException::forProvider('anthropic'));
        $log = Log::spy();

        try {
            (new SummarizeConversationJob($this->stored->id))->handle();
            $this->fail('The job did not throw.');
        } catch (AiProviderUnavailableException $exception) {
            (new SummarizeConversationJob($this->stored->id))->failed($exception);
        }

        $this->assertSame(0, ConversationSummary::query()->count());
        $log->shouldHaveReceived('warning')->once()->with('The conversation summary failed on the queue. The conversation continues without it.', [
            'conversation_id' => $this->stored->id,
            'exception' => AiProviderUnavailableException::class,
        ]);
    }
}
