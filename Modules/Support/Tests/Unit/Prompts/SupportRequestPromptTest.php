<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Modules\Support\Models\SupportRequest;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Users\Enums\Channel;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestPromptTest extends TestCase
{
    #[Test]
    public function it_gives_the_task_of_a_draft_answer_and_then_the_text_of_the_writer_as_a_block(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('Why is my final fare higher?'));

        $this->assertStringStartsWith('Task: write a draft answer to the support request below. An admin reads the draft', $prompt);
        $this->assertStringEndsWith("<support_request>\nWhy is my final fare higher?\n</support_request>", $prompt);
    }

    #[Test]
    public function it_names_the_app_of_the_writer(): void
    {
        $this->assertStringContainsString(
            'from the user app, as a rider',
            SupportRequestPrompt::for($this->supportRequest('Hello', Channel::UserApp)),
        );
        $this->assertStringContainsString(
            'from the driver app, as a driver',
            SupportRequestPrompt::for($this->supportRequest('Hello', Channel::DriverApp)),
        );
    }

    #[Test]
    public function it_says_if_the_writer_attached_a_trip(): void
    {
        $this->assertStringContainsString(
            'attached no trip',
            SupportRequestPrompt::for($this->supportRequest('Hello')),
        );
        $this->assertStringContainsString(
            'attached one trip',
            SupportRequestPrompt::for($this->supportRequest('Hello', tripId: 7)),
        );
    }

    #[Test]
    public function it_cuts_a_support_request_at_its_maximum_length(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest(str_repeat('a', SupportRequest::MaxBodyLength + 50)));

        $this->assertStringEndsWith("<support_request>\n".str_repeat('a', SupportRequest::MaxBodyLength)."\n</support_request>", $prompt);
    }

    private function supportRequest(string $body, Channel $channel = Channel::UserApp, ?int $tripId = null): SupportRequest
    {
        return new SupportRequest(['channel' => $channel, 'trip_id' => $tripId, 'body' => $body]);
    }
}
