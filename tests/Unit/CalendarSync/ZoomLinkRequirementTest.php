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
 * organizer the save will persist to have Zoom connected.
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
     * Runs the rule with the session/database parts stubbed: users 5, 7 and 8
     * are in the company (99 is not), the signed-in user is 8, a new meeting's
     * default host (deal agent) is 5, and a saved meeting's organizer is 6.
     *
     * @param  class-string<StoreRequest|UpdateRequest>  $requestClass
     */
    private function linkErrors(string $requestClass, array $input, array $stubs = []): array
    {
        $stubs += ['signedIn' => 8, 'defaultHost' => 5, 'savedOrganizer' => 6, 'update' => $requestClass === UpdateRequest::class];
        $request = ($requestClass === StoreRequest::class
            ? new class extends StoreRequest
            {
                public array $stubs = [];

                protected function updatesExistingMeeting(): bool { return $this->stubs['update']; }

                protected function zoomCompanyId(): ?int { return 1; }

                protected function signedInUserId(): ?int { return $this->stubs['signedIn']; }

                protected function userInCompany(int $userId, int $companyId): bool { return in_array($userId, [5, 7, 8], true); }

                protected function defaultHostForNewMeeting(): ?int { return $this->stubs['defaultHost']; }

                protected function savedMeetingOrganizerId(): ?int { return $this->stubs['savedOrganizer']; }
            }
            : new class extends UpdateRequest
            {
                public array $stubs = [];

                protected function updatesExistingMeeting(): bool { return $this->stubs['update']; }

                protected function zoomCompanyId(): ?int { return 1; }

                protected function signedInUserId(): ?int { return $this->stubs['signedIn']; }

                protected function userInCompany(int $userId, int $companyId): bool { return in_array($userId, [5, 7, 8], true); }

                protected function defaultHostForNewMeeting(): ?int { return $this->stubs['defaultHost']; }

                protected function savedMeetingOrganizerId(): ?int { return $this->stubs['savedOrganizer']; }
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

    public function test_a_chosen_host_with_zoom_connected_needs_no_link(): void
    {
        $this->fakeOl(true);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
        $this->assertCheckedUser(7);
    }

    public function test_a_chosen_host_without_zoom_needs_a_link(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
    }

    public function test_create_without_a_host_checks_the_default_host_it_will_save(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(StoreRequest::class, ['location' => 'zoom']));
        $this->assertCheckedUser(5);
    }

    public function test_create_with_crm_meeting_host_off_checks_the_signed_in_user(): void
    {
        $this->setFeatureFlag('crm.meeting-host', false);
        $this->fakeOl(true);

        $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]);
        $this->assertCheckedUser(8);
    }

    public function test_another_companys_host_is_not_checked(): void
    {
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 99]));
        Http::assertNothingSent();
    }

    public function test_update_checks_the_saved_organizer_and_ignores_a_sent_host(): void
    {
        $this->fakeOl(false);

        $this->assertNotEmpty($this->linkErrors(UpdateRequest::class, ['location' => 'zoom', 'host_id' => 7, 'id' => 3]));
        $this->assertCheckedUser(6);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/crm/events/integrations/7'));
    }

    public function test_the_store_request_on_the_update_route_also_checks_the_saved_organizer(): void
    {
        $this->fakeOl(true);

        $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7, 'id' => 3], ['update' => true]);
        $this->assertCheckedUser(6);
    }

    public function test_a_meeting_id_sent_on_create_is_ignored(): void
    {
        $this->fakeOl(true);

        $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'id' => 3]);
        $this->assertCheckedUser(5);
    }

    public function test_a_stale_cached_no_is_confirmed_with_ol_before_refusing(): void
    {
        Cache::put(\App\Services\CalendarSyncService::zoomAvailabilityCacheKey(7), 'no', now()->addMinutes(2));
        $this->fakeOl(true);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom', 'host_id' => 7]));
        $this->assertCheckedUser(7);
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

    public function test_no_check_without_an_organizer(): void
    {
        $this->setFeatureFlag('crm.meeting-host', false);
        $this->fakeOl(false);

        $this->assertSame([], $this->linkErrors(StoreRequest::class, ['location' => 'zoom'], ['signedIn' => null]));
        Http::assertNothingSent();
    }
}
