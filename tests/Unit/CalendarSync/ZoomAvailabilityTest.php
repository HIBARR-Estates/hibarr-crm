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
        Http::fake(['ol.test/*' => Http::response(['data' => ['canAutoCreate' => true]])]);

        $this->assertTrue(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/crm/events/zoom/availability/12'));
    }

    public function test_a_user_without_zoom_must_paste_a_link(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['canAutoCreate' => false]])]);

        $this->assertFalse(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
    }

    public function test_an_unanswered_check_is_unknown_not_a_refusal(): void
    {
        Http::fake(['ol.test/*' => Http::response(['message' => 'down'], 503)]);

        $this->assertNull(app(CalendarSyncService::class)->zoomAutoCreateAvailable(12));
    }

    public function test_the_answer_is_cached_per_user(): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => ['canAutoCreate' => true]])]);
        $service = app(CalendarSyncService::class);

        $service->zoomAutoCreateAvailable(12);
        $service->zoomAutoCreateAvailable(12);

        Http::assertSentCount(1);
    }
}
