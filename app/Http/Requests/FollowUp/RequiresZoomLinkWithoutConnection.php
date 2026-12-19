<?php

namespace App\Http\Requests\FollowUp;

use App\Models\DealFollowUp;
use App\Models\User;
use App\Scopes\ActiveScope;
use App\Services\CalendarSyncService;
use App\Support\FeatureFlags;
use App\Support\MeetingAttendeeResolver;
use Illuminate\Validation\Validator;

/**
 * A Zoom meeting without a link is created by OL on the organizer's connected
 * Zoom account. When OL says the organizer has no usable Zoom connection,
 * nothing would create it, so a pasted link is required. An unanswered check
 * (null) keeps the link optional. Shared by the store and update requests.
 */
trait RequiresZoomLinkWithoutConnection
{
    protected function requireZoomLinkWithoutConnection(Validator $validator): void
    {
        if ($this->location !== CalendarSyncService::PLATFORM_ZOOM
            || $this->filled('meeting_link')
            || $validator->errors()->has('meeting_link')
            || ! CalendarSyncService::zoomSyncEnabled()) {
            return;
        }

        $organizerId = $this->zoomOrganizerId();
        if (! $organizerId) {
            return;
        }

        // A cached "no" is confirmed with OL before the save is refused: the
        // organizer may have connected Zoom since it was cached.
        $syncService = app(CalendarSyncService::class);
        if ($syncService->zoomAutoCreateAvailable($organizerId) === false
            && $syncService->zoomAutoCreateAvailable($organizerId, true) === false) {
            $validator->errors()->add('meeting_link', __('messages.zoomLinkRequiredNotConnected'));
        }
    }

    /**
     * The organizer the save will persist and send to OL, so the check is
     * about the right person's Zoom:
     * - update: the saved meeting's organizer (MeetingAttendeeResolver);
     *   updateFollow never changes the host, so a sent host_id is ignored;
     * - create with crm.meeting-host on: the chosen host (in this company),
     *   else the same default host followUpStore saves (defaultHostUserId);
     * - create with it off: the signed-in user, who becomes added_by.
     */
    protected function zoomOrganizerId(): ?int
    {
        if ($this->updatesExistingMeeting()) {
            return $this->savedMeetingOrganizerId();
        }

        if (! FeatureFlags::enabled('crm.meeting-host')) {
            return $this->signedInUserId();
        }

        $companyId = $this->zoomCompanyId();
        if ($this->filled('host_id')) {
            return $companyId && $this->userInCompany((int) $this->host_id, $companyId)
                ? (int) $this->host_id
                : null;
        }

        return $this->defaultHostForNewMeeting();
    }

    /** The organizer of the meeting being updated, if it is in this company. */
    protected function savedMeetingOrganizerId(): ?int
    {
        $companyId = $this->zoomCompanyId();
        if (! $this->filled('id') || ! $companyId) {
            return null;
        }

        $id = $this->input('id');
        if (! is_scalar($id) || (int) $id <= 0) {
            return null;
        }

        $existing = DealFollowUp::find((int) $id);

        return $existing && $existing->belongsToCompany($companyId)
            ? MeetingAttendeeResolver::organizerUserId($existing)
            : null;
    }

    /** The host followUpStore gives a new meeting when none is chosen. */
    protected function defaultHostForNewMeeting(): ?int
    {
        $draft = new DealFollowUp();
        $draft->deal_id = $this->filled('deal_id') ? (int) $this->deal_id : null;
        $draft->lead_id = $this->filled('lead_id') ? (int) $this->lead_id : null;
        // followUpStore takes a deal's lead when only deal_id is sent, and the
        // default host may be that lead's owner.
        if (! $draft->lead_id && $draft->deal_id) {
            $draft->lead_id = \App\Models\Deal::query()->whereKey($draft->deal_id)->value('lead_id');
        }
        $draft->added_by = $this->signedInUserId();

        return $draft->defaultHostUserId();
    }

    /**
     * Only an update names an existing meeting: on create a client-supplied
     * id must not pick someone else's meeting organizer.
     */
    protected function updatesExistingMeeting(): bool
    {
        return $this instanceof UpdateRequest || $this->routeIs('deals.follow_up_update');
    }

    protected function zoomCompanyId(): ?int
    {
        $id = company()?->id;

        return $id ? (int) $id : null;
    }

    protected function signedInUserId(): ?int
    {
        $id = user()?->id;

        return $id ? (int) $id : null;
    }

    protected function userInCompany(int $userId, int $companyId): bool
    {
        return User::query()
            ->withoutGlobalScope(ActiveScope::class)
            ->where('company_id', $companyId)
            ->whereKey($userId)
            ->exists();
    }
}
