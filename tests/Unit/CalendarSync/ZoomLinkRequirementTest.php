<?php

namespace Tests\Unit\CalendarSync;

use App\Http\Requests\FollowUp\StoreRequest;
use App\Http\Requests\FollowUp\UpdateRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * RequiresZoomLinkWithoutConnection: a Zoom meeting with no link needs the
 * organizer (here the host, crm.meeting-host on) to have Zoom connected.
 */
class ZoomLinkRequirementTest extends TestCase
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
        $this->setFeatureFlag('crm.meeting-host', true);
    }

    private function fakeOl(bool $connected): void
    {
        Http::fake(['ol.test/*' => Http::response(['data' => [
            'zoomCrmMeetingSync' => true,
            'integrations' => [['slug' => 'zoom-oauth', 'name' => 'Zoom', 'connected' => $connected, 'needsReauth' => false]],
        ]])]);
    }

    /** @param class-string<StoreRequest|UpdateRequest> $requestClass */
    private function linkErrors(string $requestClass, array $input): array
    {
        $request = $requestClass::create('/', 'POST', $input);
        $request->setContainer(app());
        $validator = Validator::make($input, []);
        (fn () => $this->requireZoomLinkWithoutConnection($validator))->call($request);

        return $validator->errors()->get('meeting_link');
    }

    public function test_a_host_with_zoom_connected_needs_no_link(): void
    {
        $this->fakeOl(true);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/crm/events/integrations/7'));
    }

    public function test_a_host_without_zoom_needs_a_link_on_store_and_update(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
        $this->assertNotEmpty($this->linkErrors(UpdateRequest::class, ['location' => 'zoom', 'host_id' => 7]));
    }

    public function test_a_pasted_link_is_always_enough(): void
    {
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, [
            'location' => 'zoom', 'host_id' => 7, 'meeting_link' => 'https://zoom.us/j/123',
        ]));
        Http::assertNothingSent();
    }

    public function test_the_link_stays_optional_when_ol_cannot_answer(): void
    {
        Http::fake(['ol.test/*' => Http::response([], 503)]);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
    }

    public function test_no_check_while_crm_zoom_meeting_sync_is_off(): void
    {
        $this->setFeatureFlag('crm.zoom-meeting-sync', false);
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
        Http::assertNothingSent();
    }
}
