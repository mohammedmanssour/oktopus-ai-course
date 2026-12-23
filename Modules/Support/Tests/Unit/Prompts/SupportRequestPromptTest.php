<?php

namespace Modules\Support\Tests\Unit\Prompts;

use Illuminate\Support\Carbon;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Prompts\SupportRequestPrompt;
use Modules\Support\Tests\Support\MakesHelpArticles;
use Modules\Users\Enums\Channel;
use Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestPromptTest extends TestCase
{
    use MakesHelpArticles;

    #[Test]
    public function it_gives_the_task_of_a_draft_answer_and_then_the_text_of_the_writer_as_a_block(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('Why is my final fare higher?'));

        $this->assertStringStartsWith('Task: write a draft answer to the support request below. An admin reads the draft', $prompt);
        $this->assertStringEndsWith("<support_request>\nWhy is my final fare higher?\n</support_request>", $prompt);
    }

    #[Test]
    public function it_gives_the_task_the_facts_of_the_request_the_trip_and_the_text_of_the_writer_in_this_sequence(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('Why is my final fare higher?', tripId: 7));

        $positions = array_map(fn (string $text): int|false => strpos($prompt, $text), ['Task:', '<request_context>', '</request_context>', 'The writer attached trip 7', '<support_request>']);

        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    #[Test]
    public function it_names_the_app_and_the_role_of_the_writer_in_the_block_of_the_request(): void
    {
        $this->assertStringContainsString(
            "App: the user app.\nRole of the writer: rider.\n</request_context>",
            SupportRequestPrompt::for($this->supportRequest('Hello', Channel::UserApp)),
        );
        $this->assertStringContainsString(
            "App: the driver app.\nRole of the writer: driver.\n</request_context>",
            SupportRequestPrompt::for($this->supportRequest('Hello', Channel::DriverApp)),
        );
    }

    #[Test]
    public function it_says_if_the_writer_attached_a_trip(): void
    {
        $this->assertStringContainsString(
            'The writer attached no trip to it.',
            SupportRequestPrompt::for($this->supportRequest('Hello')),
        );
    }

    #[Test]
    public function for_a_rider_it_names_the_attached_trip_and_tells_the_model_to_read_it(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('Hello', Channel::UserApp, tripId: 7));

        $this->assertStringContainsString('The writer attached trip 7 to it. Read it with the LookupTrip tool before you write the draft.', $prompt);
        $this->assertStringNotContainsString('cannot see', $prompt);
    }

    #[Test]
    public function for_a_driver_it_names_the_attached_trip_and_the_tool_that_reads_a_trip_that_the_driver_drove(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('Hello', Channel::DriverApp, tripId: 7));

        $this->assertStringContainsString('The writer attached trip 7 to it. Read it with the LookupDrivenTrip tool before you write the draft.', $prompt);
        $this->assertStringNotContainsString('cannot see', $prompt);
    }

    #[Test]
    public function it_names_the_id_of_the_support_request_first_in_the_block_of_the_request(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('Hello'));

        $this->assertStringContainsString("\n\n<request_context>\nSupport request: 19.\nSent on: ", $prompt);
    }

    #[Test]
    public function it_cuts_a_support_request_at_its_maximum_length(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest(str_repeat('a', SupportRequest::MaxBodyLength + 50)));

        $this->assertStringEndsWith("<support_request>\n".str_repeat('a', SupportRequest::MaxBodyLength)."\n</support_request>", $prompt);
    }

    #[Test]
    public function it_gives_the_moment_when_the_writer_sent_it_in_the_time_zone_of_the_writer(): void
    {
        $prompt = SupportRequestPrompt::for($this->supportRequest('My trip to the airport today was too expensive.'));

        $this->assertStringContainsString("\nSent on: Thursday, 12 November 2026, at 20:02, in the time zone of the writer: Asia/Dubai.\n", $prompt);
    }

    #[Test]
    public function the_help_articles_are_a_block_after_the_facts_of_the_request_and_before_the_trip_and_the_text_of_the_writer(): void
    {
        $supportRequest = $this->supportRequest('How do I pay my trip?', tripId: 7);

        $prompt = SupportRequestPrompt::for($supportRequest, $this->retrieved());

        $this->assertStringContainsString("</request_context>\n\n<help_articles>\n<help_article slug=\"pay-an-unpaid-trip\" title=\"Settle an unpaid trip\">\nOpen the trip in the app, and tap Pay.\n</help_article>\n</help_articles>\n\nThe writer attached trip 7 to it.", $prompt);
        $this->assertStringEndsWith("<support_request>\nHow do I pay my trip?\n</support_request>", $prompt);
        $this->assertStringNotContainsString('help_articles', SupportRequestPrompt::for($supportRequest));
    }

    private function supportRequest(string $body, Channel $channel = Channel::UserApp, ?int $tripId = null): SupportRequest
    {
        $supportRequest = new SupportRequest(['channel' => $channel, 'trip_id' => $tripId, 'body' => $body]);
        $supportRequest->id = 19;
        $supportRequest->created_at = Carbon::parse('2026-11-12 16:02:00', 'UTC');

        return $supportRequest->setRelation('user', User::factory()->make(['timezone' => 'Asia/Dubai']));
    }
}
