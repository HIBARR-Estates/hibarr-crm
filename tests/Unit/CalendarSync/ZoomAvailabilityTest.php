<?php

namespace Tests\Unit\CalendarSync;

use App\Services\CalendarSyncService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZoomAvailabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.ol.base_url' => 'https://ol.test/v1',
            'services.ol.api_key' => 'test-key',
        ]);
        Cache::flush();
    }

    public function test_a_user_with_zoom_connected_can_have_meetings_created(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['zoomCrmMeetingSync' => true, 'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => true, 'needsReauth' => false], ['slug' => 'zoho-calendar', 'name' => 'Zoho Calendar', 'connected' => true, 'needsReauth' => false]]]])]);

        $this->assertTrue(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/crm/events/integrations/12'));
    }

    public function test_a_user_without_zoom_must_paste_a_link(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['zoomCrmMeetingSync' => true, 'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => false, 'needsReauth' => false], ['slug' => 'zoho-calendar', 'name' => 'Zoho Calendar', 'connected' => true, 'needsReauth' => false]]]])]);

        $this->assertFalse(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
    }

    public function test_a_zoom_connection_that_needs_reauthenticating_cannot_be_used(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['zoomCrmMeetingSync' => true, 'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => true, 'needsReauth' => true], ['slug' => 'zoho-calendar', 'name' => 'Zoho Calendar', 'connected' => true, 'needsReauth' => false]]]])]);

        $this->assertFalse(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
    }

    public function test_no_auto_create_while_ol_zoom_meeting_sync_is_off(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['zoomCrmMeetingSync' => false, 'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => true, 'needsReauth' => false], ['slug' => 'zoho-calendar', 'name' => 'Zoho Calendar', 'connected' => true, 'needsReauth' => false]]]])]);

        $this->assertFalse(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
    }

    public function test_an_unanswered_check_is_unknown_not_a_refusal(): void
    {
        Http::fake(['ol.test/*' => Http::response(['message' => 'down'], 503)]);

        $this->assertNull(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
    }

    public function test_the_answer_is_cached_per_user(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['zoomCrmMeetingSync' => true, 'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => true, 'needsReauth' => false], ['slug' => 'zoho-calendar', 'name' => 'Zoho Calendar', 'connected' => true, 'needsReauth' => false]]]])]);
        $service = app(CalendarSyncService::class);

        $service->zoomAutoCreateAvailable(12);
        $service->zoomAutoCreateAvailable(12);

        Http::assertSentCount(1);
    }
}
