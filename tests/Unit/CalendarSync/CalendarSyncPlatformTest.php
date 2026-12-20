<?php

namespace Tests\Unit\CalendarSync;

use App\Models\DealFollowUp;
use App\Services\CalendarSyncService;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class CalendarSyncPlatformTest extends TestCase
{
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
    }

    public function test_zoom_stays_on_the_zoho_flow_while_crm_zoom_meeting_sync_is_off(): void
    {
        $this->setFeatureFlag('crm.zoom-meeting-sync', false);

        $this->assertSame('zoho', CalendarSyncService::platformFor($this->followUp('zoom', null)));
        $this->assertSame('zoho', CalendarSyncService::platformFor(
            $this->followUp('zoom', 'https://us06web.zoom.us/j/81234567890?pwd=abc', '81234567890', 'zoom'),
        ));
    }

    private function followUp(string $location, ?string $link, ?string $meetingId = null, ?string $provider = null): DealFollowUp
    {
        $followUp = new DealFollowUp();
        $followUp->location = $location;
        $followUp->meeting_link = $link;
        $followUp->meeting_id = $meetingId;
        $followUp->meeting_provider = $provider;

        return $followUp;
    }

    public function test_zoom_without_a_link_is_created_through_zoom(): void
    {
        $this->assertSame('zoom', CalendarSyncService::platformFor($this->followUp('zoom', null)));
        $this->assertSame('zoom', CalendarSyncService::platformFor($this->followUp('zoom', '  ')));
    }

    public function test_zoom_with_the_link_ol_created_stays_on_zoom(): void
    {
        $followUp = $this->followUp('zoom', 'https://us06web.zoom.us/j/81234567890?pwd=abc', '81234567890', 'zoom');

        $this->assertSame('zoom', CalendarSyncService::platformFor($followUp));
    }

    public function test_an_imported_zoom_link_with_its_meeting_id_keeps_the_zoho_flow(): void
    {
        // e.g. DealCreationService stores an external link and id together.
        $followUp = $this->followUp('zoom', 'https://us06web.zoom.us/j/81234567890?pwd=abc', '81234567890');

        $this->assertSame('zoho', CalendarSyncService::platformFor($followUp));
    }

    public function test_a_link_the_user_replaced_wins_over_the_ol_meeting(): void
    {
        $followUp = $this->followUp('zoom', 'https://zoom.us/j/999?pwd=x', '81234567890', 'zoom');

        $this->assertSame('zoho', CalendarSyncService::platformFor($followUp));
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

    public function test_a_replacement_link_that_only_contains_the_ol_meeting_id_wins(): void
    {
        // Review: a substring match would keep this on the OL meeting.
        $followUp = $this->followUp('zoom', 'https://zoom.us/j/99123456789', '123456789', 'zoom');

        $this->assertSame('zoho', CalendarSyncService::platformFor($followUp));
    }

    public function test_the_meeting_id_is_read_whole_from_zoom_join_links_only(): void
    {
        $this->assertSame('81234567890', CalendarSyncService::zoomMeetingIdFromLink('https://us06web.zoom.us/j/81234567890?pwd=abc'));
        $this->assertSame('81234567890', CalendarSyncService::zoomMeetingIdFromLink('https://zoom.us/wc/join/81234567890'));
        $this->assertNull(CalendarSyncService::zoomMeetingIdFromLink('https://example.com/j/81234567890'));
        $this->assertNull(CalendarSyncService::zoomMeetingIdFromLink('https://zoom.us/my/room?id=81234567890'));
    }

    public function test_other_locations_use_zoho(): void
    {
        $this->assertSame('zoho', CalendarSyncService::platformFor($this->followUp('google_meet', null)));
        $this->assertSame('zoho', CalendarSyncService::platformFor($this->followUp('office', null)));
    }
}
