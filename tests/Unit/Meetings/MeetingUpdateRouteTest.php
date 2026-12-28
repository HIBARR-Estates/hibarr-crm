<?php

namespace Tests\Unit\Meetings;

use App\Services\Meetings\MeetingUpdateRoute;
use PHPUnit\Framework\TestCase;

class MeetingUpdateRouteTest extends TestCase
{
    public function test_a_deal_meeting_goes_through_the_deal_the_request_names(): void
    {
        $this->assertSame([MeetingUpdateRoute::DEAL, 7], MeetingUpdateRoute::resolve(7, 3, 7, 3));
    }

    public function test_a_deal_meeting_goes_through_its_deal_when_the_request_sends_only_the_lead(): void
    {
        // The deal's follow-up restriction must not be skipped by leaving deal_id out.
        $this->assertSame([MeetingUpdateRoute::DEAL, 7], MeetingUpdateRoute::resolve(null, 3, 7, 3));
    }

    public function test_a_lead_only_meeting_goes_through_its_lead(): void
    {
        $this->assertSame([MeetingUpdateRoute::LEAD, 3], MeetingUpdateRoute::resolve(null, 3, null, 3));
    }

    public function test_a_lead_only_meeting_is_refused_through_another_lead(): void
    {
        $this->assertSame([MeetingUpdateRoute::MISMATCH, null], MeetingUpdateRoute::resolve(null, 4, null, 3));
    }

    public function test_a_lead_only_meeting_is_refused_without_a_lead(): void
    {
        $this->assertSame([MeetingUpdateRoute::MISMATCH, null], MeetingUpdateRoute::resolve(null, null, null, 3));
    }
}
