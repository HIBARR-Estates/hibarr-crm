<?php

namespace App\Http\Requests\FollowUp;

use App\Models\DealFollowUp;
use App\Services\CalendarSyncService;
use Illuminate\Validation\Validator;

/**
 * A Zoom meeting without a link is created by OL on the connected Zoom
 * account of the person booking it. When OL says they have no usable Zoom
 * connection, nothing would create it, so a pasted link is required. An unanswered check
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
     * Whose Zoom a linkless save would use: always the signed-in user, who
     * becomes the Zoom meeting's owner (the CRM sends them as zoomUserId).
     * Never the host, so making someone the host cannot spend their Zoom
     * account. An update of a meeting that already has its OL Zoom meeting
     * needs no check: it stays with the account that created it.
     */
    protected function zoomOrganizerId(): ?int
    {
        if ($this->updatesExistingMeeting() && $this->savedMeetingHasOlZoomMeeting()) {
            return null;
        }

        return $this->signedInUserId();
    }

    /** The meeting being updated (in this company) already has OL's Zoom meeting. */
    protected function savedMeetingHasOlZoomMeeting(): bool
    {
        $companyId = $this->zoomCompanyId();
        $id = $this->input('id');
        if (! $companyId || ! is_scalar($id) || (int) $id <= 0) {
            return false;
        }

        $existing = DealFollowUp::find((int) $id);

        return $existing
            && $existing->belongsToCompany($companyId)
            && $existing->meeting_provider === CalendarSyncService::PLATFORM_ZOOM
            && trim((string) $existing->meeting_link) !== '';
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
}
