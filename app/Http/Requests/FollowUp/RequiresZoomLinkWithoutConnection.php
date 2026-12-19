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

        if (app(CalendarSyncService::class)->zoomAutoCreateAvailable($organizerId) === false) {
            $validator->errors()->add('meeting_link', __('messages.zoomLinkRequiredNotConnected'));
        }
    }

    /**
     * The meeting's organizer, as MeetingAttendeeResolver::organizerUserId()
     * picks it. Client-supplied ids count only inside the signed-in user's
     * company: a host_id of another company's user is ignored (the update
     * request does not validate host_id), and so is another company's meeting.
     */
    protected function zoomOrganizerId(): ?int
    {
        $companyId = $this->zoomCompanyId();

        if (FeatureFlags::enabled('crm.meeting-host') && $this->filled('host_id')
            && $companyId && $this->userInCompany((int) $this->host_id, $companyId)) {
            return (int) $this->host_id;
        }

        if ($this->updatesExistingMeeting() && $this->filled('id') && $companyId) {
            $existing = DealFollowUp::find($this->id);
            if ($existing && $existing->belongsToCompany($companyId)) {
                return MeetingAttendeeResolver::organizerUserId($existing);
            }
        }

        return $this->signedInUserId();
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
