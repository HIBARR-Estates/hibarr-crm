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
 * RequiresZoomLinkWithoutConnection: a linkless Zoom meeting is created with
 * the signed-in user's own Zoom account (never the host's), so their
 * connection decides whether a pasted link is needed.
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

    /**
     * Runs the rule with the session/database parts stubbed: the signed-in
     * user is 8; `hasOlZoom` says whether the meeting being updated already
     * has OL's Zoom meeting.
     *
     * @param  class-string<StoreRequest|UpdateRequest>  $requestClass
     */
    private function linkErrors(string $requestClass, array $input, array $stubs = []): array
    {
        $stubs += ['signedIn' => 8, 'hasOlZoom' => false, 'update' => $requestClass === UpdateRequest::class];
        $request = ($requestClass === StoreRequest::class
            ? new class extends StoreRequest
            {
                public array $stubs = [];

                protected function updatesExistingMeeting(): bool { return $this->stubs['update']; }

                protected function signedInUserId(): ?int { return $this->stubs['signedIn']; }

                protected function savedMeetingHasOlZoomMeeting(): bool { return $this->stubs['hasOlZoom']; }
            }
            : new class extends UpdateRequest
            {
                public array $stubs = [];

                protected function updatesExistingMeeting(): bool { return $this->stubs['update']; }

                protected function signedInUserId(): ?int { return $this->stubs['signedIn']; }

                protected function savedMeetingHasOlZoomMeeting(): bool { return $this->stubs['hasOlZoom']; }
            })::create('/', 'POST', $input);
        $request->stubs = $stubs;
        $request->setContainer(app());
        $validator = Validator::make($input, []);
        (fn () => $this->requireZoomLinkWithoutConnection($validator))->call($request);

        return $validator->errors()->get('meeting_link');
    }

    private function assertCheckedUser(int $userId): void
    {
        Http::assertSent(fn ($request) => str_ends_with($request->url(), "/crm/events/integrations/{$userId}"));
    }

    public function test_signed_in_user_with_zoom_needs_no_link(): void
    {
        $this->fakeOl(true);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom']));
        $this->assertCheckedUser(8);
    }

    public function test_signed_in_user_without_zoom_needs_a_link(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(StoreRequest::class, ['location' => 'zoom']));
    }

    public function test_the_hosts_zoom_is_never_checked_or_used(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
        $this->assertCheckedUser(8);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/crm/events/integrations/7'));
    }

    public function test_update_switching_to_zoom_checks_the_signed_in_user(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(UpdateRequest::class, ['location' => 'zoom', 'id' => 3]));
        $this->assertCheckedUser(8);
    }

    public function test_update_of_a_meeting_that_has_its_zoom_meeting_needs_no_check(): void
    {
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(UpdateRequest::class, ['location' => 'zoom', 'id' => 3], ['hasOlZoom' => true]));
        Http::assertNothingSent();
    }

    public function test_a_meeting_id_sent_on_create_is_ignored(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'id' => 3], ['hasOlZoom' => true]));
        $this->assertCheckedUser(8);
    }

    public function test_a_stale_cached_no_is_confirmed_with_ol_before_refusing(): void
    {
        Cache::put(\App\Services\CalendarSyncService::zoomAvailabilityCacheKey(8), 'no', now()->addMinutes(2));
        $this->fakeOl(true);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom']));
        $this->assertCheckedUser(8);
    }

    public function test_a_pasted_link_is_always_enough(): void
    {
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, [
            'location' => 'zoom', 'meeting_link' => 'https://zoom.us/j/123',
        ]));
        Http::assertNothingSent();
    }

    public function test_the_link_stays_optional_when_ol_cannot_answer(): void
    {
        Http::fake(['ol.test/*' => Http::response([], 503)]);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom']));
    }

    public function test_no_check_while_crm_zoom_meeting_sync_is_off(): void
    {
        $this->setFeatureFlag('crm.zoom-meeting-sync', false);
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom']));
        Http::assertNothingSent();
    }

    public function test_no_check_without_a_signed_in_user(): void
    {
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom'], ['signedIn' => null]));
        Http::assertNothingSent();
    }
}
