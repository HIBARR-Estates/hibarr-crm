<?php

namespace Tests\Unit\CalendarSync;

use App\Http\Controllers\CalendarSyncController;
use App\Services\CalendarSyncService;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * GET meetings/zoom-availability/{userId}: only the signed-in user, the flag-off
 * answer, the JSON shape and `fresh=1`. The signed-in user (7) is stubbed,
 * as these tests run without a database.
 */
class ZoomAvailabilityEndpointTest extends TestCase
{
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.ol.base_url' => 'https://ol.test/v1',
            'services.ol.api_key' => 'test-key',
        ]);
        Cache::flush();
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
    }

    private function fakeOl(bool $connected): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => [
            'zoomCrmMeetingSync' => true,
            'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => $connected, 'needsReauth' => false]],
        ]])]);
    }

    private function ask(int $userId, array $query = []): array
    {
        $controller = new class extends CalendarSyncController
        {
            public function __construct() {}

            // The signed-in user is 7.
            protected function assertSignedInUser(int $userId): void
            {
                if ($userId !== 7) {
                    throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
                }
            }
        };

        return $controller
            ->zoomAvailability(Request::create('/', 'GET', $query), $userId, app(CalendarSyncService::class))
            ->getData(true);
    }

    public function test_answers_whether_the_users_zoom_can_create_the_meeting(): void
    {
        $this->fakeOl(true);

        $this->assertSame(['canAutoCreate' => true], $this->ask(7));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/crm/events/integrations/7'));
    }

    public function test_another_users_zoom_is_not_found_and_ol_is_not_asked(): void
    {
        $this->fakeOl(true);

        try {
            $this->ask(5);
            $this->fail('Expected a 404 for someone other than the signed-in user.');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            Http::assertNothingSent();
        }
    }

    public function test_answers_false_without_asking_ol_while_the_flag_is_off(): void
    {
        $this->setFeatureFlag('crm.zoom-meeting-sync', false);
        $this->fakeOl(true);

        $this->assertSame(['canAutoCreate' => false], $this->ask(7));
        Http::assertNothingSent();
    }

    public function test_answers_null_when_ol_cannot_say(): void
    {
        Http::fake(['ol.test/*' => Http::response([], 503)]);

        $this->assertSame(['canAutoCreate' => null], $this->ask(7));
    }

    public function test_fresh_skips_a_cached_no(): void
    {
        Cache::put(CalendarSyncService::zoomAvailabilityCacheKey(7), 'no', now()->addMinutes(2));
        $this->fakeOl(true);

        $this->assertSame(['canAutoCreate' => false], $this->ask(7));
        Http::assertNothingSent();

        $this->assertSame(['canAutoCreate' => true], $this->ask(7, ['fresh' => '1']));
        $this->assertSame(['canAutoCreate' => true], $this->ask(7), 'the fresh answer is cached');
    }
}
