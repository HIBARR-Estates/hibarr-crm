<?php

namespace Tests\Unit\CalendarSync;

use App\Models\DealFollowUp;
use App\Services\CalendarSyncService;
use Tests\TestCase;

class CalendarSyncPlatformTest extends TestCase
{
    private function followUp(string $location, ?string $link, ?string $meetingId = null): DealFollowUp
    {
        $followUp = new DealFollowUp();
        $followUp->location = $location;
        $followUp->meeting_link = $link;
        $followUp->meeting_id = $meetingId;

        return $followUp;
    }

    public function test_zoom_without_a_link_is_created_through_zoom(): void
    {
        $this->assertSame('zoom', CalendarSyncService::platformFor($this->followUp('zoom', null)));
        $this->assertSame('zoom', CalendarSyncService::platformFor($this->followUp('zoom', '  ')));
    }

    public function test_zoom_with_the_link_ol_created_stays_on_zoom(): void
    {
        $followUp = $this->followUp('zoom', 'https://us06web.zoom.us/j/81234567890?pwd=abc', '81234567890');

        $this->assertSame('zoom', CalendarSyncService::platformFor($followUp));
    }

    public function test_a_pasted_zoom_link_keeps_the_zoho_calendar_flow(): void
    {
        $this->assertSame('zoho', CalendarSyncService::platformFor(
            $this->followUp('zoom', 'https://zoom.us/j/999?pwd=x'),
        ));
        $this->assertSame('zoho', CalendarSyncService::platformFor(
            $this->followUp('zoom', 'https://zoom.us/j/999?pwd=x', '81234567890'),
        ));
    }

    public function test_other_locations_use_zoho(): void
    {
        $this->assertSame('zoho', CalendarSyncService::platformFor($this->followUp('google_meet', null)));
        $this->assertSame('zoho', CalendarSyncService::platformFor($this->followUp('office', null)));
    }
}
