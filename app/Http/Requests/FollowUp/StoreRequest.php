<?php

namespace App\Http\Requests\FollowUp;

use App\Http\Requests\CoreRequest;
use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Services\CalendarSyncService;
use App\Support\FeatureFlags;
use App\Support\MeetingAttendeeResolver;
use DateTimeZone;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRequest extends CoreRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $rules = [
            'meeting_type_id' => 'nullable|exists:meeting_types,id',
            // Known platforms plus free-text physical place names (Other location).
            'location' => 'required|string|max:255',
            'meeting_link' => 'nullable|url',
            'start_time' => 'required|date_format:"H:i:s"',
            'reminders' => 'nullable|array',
            'reminders.*.time' => 'required_with:reminders|integer|min:1|max:1440',
            'reminders.*.type' => 'required_with:reminders|in:minute,hour,day',
            'participants' => 'nullable|array',
            'participants.*' => 'required_with:participants|integer|exists:users,id',
            'duration' => 'nullable|integer|min:1|max:600',
            'source_email_message_id' => 'nullable|uuid',
            'timezone' => [
                'nullable',
                'string',
                Rule::in(DateTimeZone::listIdentifiers()),
            ],
        ];

        // Zoom: optional while calendar sync is on — without a link the meeting
        // is created through the organizer's connected Zoom account
        // (CalendarSyncService::platformFor). With sync off nothing would
        // create it, so a link is required as before.
        $videoPlatformsRequiringLink = ['zoho_meet', 'google_meet', 'teams', 'meet', 'skype', 'other'];
        if (! FeatureFlags::enabled('integrations.zoho-calendar-sync')) {
            $videoPlatformsRequiringLink[] = 'zoom';
        }

        if (in_array($this->location, $videoPlatformsRequiringLink, true)) {
            $rules['meeting_link'] = 'required|url';
        } else {
            $rules['meeting_link'] = 'nullable|url';
        }

        if ($this->location === 'zoho') {
            $rules['participants'] = 'required|array|min:1';
            $rules['participants.*'] = 'required|integer|exists:users,id';
        }

        if ($this->filled('lead_id')) {
            $lead = Lead::findOrFail($this->lead_id);
            $rules['lead_id'] = 'required|exists:leads,id';
            $rules['deal_id'] = 'nullable|exists:deals,id';
            $rules['next_follow_up_date'] = 'required|date_format:"d-m-Y"|after_or_equal:'.$lead->created_at->format('d-m-Y');
            $companyId = $lead->company_id;
        } else {
            $deal = Deal::findOrFail($this->deal_id);
            $rules['deal_id'] = 'required|exists:deals,id';
            $rules['next_follow_up_date'] = 'required|date_format:"d-m-Y"|after_or_equal:'.$deal->created_at->format('d-m-Y');
            $companyId = $deal->company_id;
        }

        // Host is who gets the attendance-confirmation prompt and is granted
        // authority to confirm/snooze it — unlike participants (a display/
        // invite list only), an unscoped host_id would let a client hand a
        // meeting's confirmation queue entry to a user outside this company.
        $rules['host_id'] = [
            'nullable',
            'integer',
            Rule::exists('users', 'id')->where('company_id', $companyId),
        ];

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->requireZoomLinkWithoutConnection($validator);
        });

        $validator->after(function (Validator $validator) {
            if (!$this->filled('lead_id') || !$this->filled('deal_id')) {
                return;
            }

            $dealBelongsToLead = Deal::where('id', $this->deal_id)
                ->where('lead_id', $this->lead_id)
                ->exists();

            if (!$dealBelongsToLead) {
                $validator->errors()->add('deal_id', __('messages.invalidDealForLead'));
            }
        });
    }

    /**
     * A Zoom meeting without a link is created by OL on the organizer's
     * connected Zoom account. When OL says the organizer has no usable Zoom
     * connection, nothing would create it, so a pasted link is required. An
     * unanswered check (null) keeps the link optional.
     */
    private function requireZoomLinkWithoutConnection(Validator $validator): void
    {
        if ($this->location !== CalendarSyncService::PLATFORM_ZOOM
            || $this->filled('meeting_link')
            || $validator->errors()->has('meeting_link')
            || ! FeatureFlags::enabled('integrations.zoho-calendar-sync')) {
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

    /** The meeting's organizer, as MeetingAttendeeResolver::organizerUserId() picks it. */
    private function zoomOrganizerId(): ?int
    {
        if (FeatureFlags::enabled('crm.meeting-host') && $this->filled('host_id')) {
            return (int) $this->host_id;
        }

        if ($this->filled('id') && ($existing = DealFollowUp::find($this->id))) {
            return MeetingAttendeeResolver::organizerUserId($existing);
        }

        return user()?->id ? (int) user()->id : null;
    }
}
