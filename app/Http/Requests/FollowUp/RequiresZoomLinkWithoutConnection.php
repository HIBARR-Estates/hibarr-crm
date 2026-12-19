<?php

namespace App\Http\Requests\FollowUp;

use App\Models\DealFollowUp;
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

        if (app(CalendarSyncService::class)->zoomAutoCreateAvailable($organizerId) === false) {
            $validator->errors()->add('meeting_link', __('messages.zoomLinkRequiredNotConnected'));
        }
    }

    /**
     * The meeting's organizer, as MeetingAttendeeResolver::organizerUserId()
     * picks it. A client-supplied meeting id is used only when that meeting
     * belongs to the signed-in user's company.
     */
    protected function zoomOrganizerId(): ?int
    {
        if (FeatureFlags::enabled('crm.meeting-host') && $this->filled('host_id')) {
            return (int) $this->host_id;
        }

        if ($this->filled('id')) {
            $existing = DealFollowUp::find($this->id);
            $companyId = company()?->id;
            if ($existing && $companyId && $existing->belongsToCompany((int) $companyId)) {
                return MeetingAttendeeResolver::organizerUserId($existing);
            }
        }

        return user()?->id ? (int) user()->id : null;
    }
}
