<?php

namespace App\Http\Requests\FollowUp;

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
     * account. Updates that keep their link already returned early above; an
     * update that clears the link must check the signed-in user.
     */
    protected function zoomOrganizerId(): ?int
    {
        return $this->signedInUserId();
    }

    protected function signedInUserId(): ?int
    {
        $id = user()?->id;

        return $id ? (int) $id : null;
    }
}
