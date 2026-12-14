<?php

namespace Modules\Support\Tests\Unit\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Support\Enums\SupportRequestCategory;
use Modules\Support\Enums\SupportRequestPriority;
use Modules\Support\Models\SupportRequest;
use Modules\Support\Models\SupportRequestTriage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SupportRequestTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function its_latest_triage_is_the_last_one_that_the_model_wrote(): void
    {
        $supportRequest = SupportRequest::factory()->create();
        SupportRequestTriage::factory()->for($supportRequest)->create();
        $last = SupportRequestTriage::factory()->for($supportRequest)->safetyReport()->create();
        SupportRequestTriage::factory()->create();

        $latest = $supportRequest->latestTriage;

        $this->assertNotNull($latest);
        $this->assertTrue($latest->is($last));
        $this->assertSame(SupportRequestCategory::Safety, $latest->category);
        $this->assertSame(SupportRequestPriority::Urgent, $latest->priority);
        $this->assertSame([], $latest->amounts);
    }

    #[Test]
    public function a_support_request_without_a_triage_has_no_latest_triage(): void
    {
        $this->assertNull(SupportRequest::factory()->create()->latestTriage);
    }
}
