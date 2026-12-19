<?php

namespace App\Observers;

use App\Enums\DealActivityType;
use App\Jobs\DeleteCalendarSyncEventJob;
use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\DealFollowUp;
use App\Services\DealActivityEventService;
use App\Services\DealAutomationService;
use App\Services\DealNotificationService;
use App\Services\Reminders\MeetingReminderSync;
use App\Services\CalendarSyncService;
use App\Support\ZoomMeetingObligations;
use App\Support\FeatureFlags;
use Illuminate\Support\Facades\Log;

class DealFollowUpObserver
{
    protected DealAutomationService $dealAutomation;

    protected DealNotificationService $notificationService;

    protected DealActivityEventService $dealActivityEventService;

    protected MeetingReminderSync $meetingReminderSync;

    public function __construct(
        DealAutomationService $dealAutomation,
        DealNotificationService $notificationService,
        DealActivityEventService $dealActivityEventService,
        MeetingReminderSync $meetingReminderSync,
    ) {
        $this->dealAutomation = $dealAutomation;
        $this->notificationService = $notificationService;
        $this->dealActivityEventService = $dealActivityEventService;
        $this->meetingReminderSync = $meetingReminderSync;
    }

    /**
     * Handle the DealFollowUp "created" event.
     */
    public function created(DealFollowUp $dealFollowUp): void
    {
        if (! isRunningInConsoleOrSeeding() && ! isSeedingData()) {
            if ($dealFollowUp->deal) {
                $this->dealAutomation->process($dealFollowUp->deal, 'followup_created');

                Log::info('[DealFollowUpObserver::created] About to call recordFollowUpCreated.', [
                    'deal_id' => $dealFollowUp->deal->id,
                    'followup_id' => $dealFollowUp->id,
                ]);

                $this->dealActivityEventService->recordFollowUpCreated($dealFollowUp->deal, $dealFollowUp);

                Log::info('[DealFollowUpObserver::created] recordFollowUpCreated completed.');
            } elseif ($dealFollowUp->lead_id && $dealFollowUp->lead) {
                // Lead follow-up (no deal attached) — same trigger idea as the deal
                // side, fired through the lead-subject automation flow.
                $this->dealAutomation->processLead($dealFollowUp->lead, DealAutomation::TRIGGER_LEAD_FOLLOWUP_CREATED);
            } else {
                Log::warning('[DealFollowUpObserver::created] No deal or lead relation found — skipping CRM event.', [
                    'deal_id' => $dealFollowUp->deal_id,
                    'lead_id' => $dealFollowUp->lead_id,
                ]);
            }
        }

        if (isSeedingData()) {
            return;
        }

        $this->notifyMeetingActivity($dealFollowUp, DealActivityType::MEETING_SCHEDULED);

        // Calendar sync is scheduled after meeting automation completes so the
        // OL payload includes meeting_link and lead/contact guest details.
    }

    /**
     * Handle the DealFollowUp "updated" event.
     */
    public function updated(DealFollowUp $dealFollowUp): void
    {
        $cancelled = $dealFollowUp->wasChanged('status') && $dealFollowUp->status === 'cancelled';

        // Not a notification: a meeting cancelled from a queue worker or
        // command must still leave Zoom. Seeding never touches Zoom.
        if ($cancelled && ! isSeedingData()) {
            $this->deleteZoomMeeting($dealFollowUp);
        }

        if ($this->shouldSkipMeetingNotification($dealFollowUp)) {
            return;
        }

        if ($cancelled) {
            $this->meetingReminderSync->cancelForFollowUp($dealFollowUp);
            $this->notifyMeetingActivity($dealFollowUp, DealActivityType::MEETING_CANCELLED);

            return;
        }

        if ($this->isIncidentalMeetingUpdate($dealFollowUp)) {
            return;
        }

        $this->notifyMeetingActivity($dealFollowUp, DealActivityType::MEETING_UPDATED);
    }

    /**
     * Handle the DealFollowUp "deleted" event.
     */
    /**
     * Columns that decide which remote meeting and calendar event a delete
     * removes. Re-read before the row goes, because the deleting code may hold
     * a copy loaded before the user pasted a link or a sync stored a new uid.
     */
    private const SYNC_COLUMNS = [
        'location',
        'meeting_link',
        'meeting_provider',
        'zoho_calendar_event_uid',
        'zoho_calendar_job_id',
        'added_by',
    ];

    public function deleting(DealFollowUp $dealFollowUp): void
    {
        $stored = DealFollowUp::query()
            ->whereKey($dealFollowUp->getKey())
            ->first(array_merge(['id'], self::SYNC_COLUMNS));

        if (! $stored) {
            return;
        }

        foreach (self::SYNC_COLUMNS as $column) {
            $dealFollowUp->setAttribute($column, $stored->getAttribute($column));
        }
        $dealFollowUp->syncOriginalAttributes(self::SYNC_COLUMNS);
    }

    public function deleted(DealFollowUp $dealFollowUp): void
    {
        if (! $this->shouldSkipMeetingNotification($dealFollowUp) && $dealFollowUp->status !== 'cancelled') {
            $this->notifyMeetingActivity($dealFollowUp, DealActivityType::MEETING_CANCELLED);
        }

        // A Zoom meeting the CRM asked OL for: the duty is read from its own
        // table. OL's delete also removes the meeting's calendar mirror, so a
        // row still on OL's link stops here; a pasted link's own calendar
        // event is deleted as before. The link and uid were re-read in
        // deleting(), so a stale copy cannot hide a newer calendar event.
        if (! isSeedingData()
            && ZoomMeetingObligations::dispatchCleanup((int) $dealFollowUp->id)
            && CalendarSyncService::isZoomManaged($dealFollowUp)) {
            return;
        }

        if (! FeatureFlags::enabled('integrations.zoho-calendar-sync')) {
            return;
        }

        $eventUid = $dealFollowUp->zoho_calendar_event_uid;
        $creatorUserId = $dealFollowUp->added_by;

        if (! $eventUid || ! $creatorUserId) {
            return;
        }

        DeleteCalendarSyncEventJob::dispatch(
            (string) $eventUid,
            (int) $creatorUserId,
            $dealFollowUp->id
        );
    }

    /**
     * A cancelled meeting the CRM asked OL to create in Zoom is removed from
     * Zoom and its Zoho Calendar mirror, so guests are told it is off. The
     * duty is read from its own table, so it holds when the user has since
     * pasted their own link, and when this model was loaded before the sync
     * job recorded it (that job hands off after OL answers). Not gated on the
     * calendar-sync flag: a meeting that exists must still be removed.
     */
    private function deleteZoomMeeting(DealFollowUp $dealFollowUp): void
    {
        ZoomMeetingObligations::dispatchCleanup((int) $dealFollowUp->id);
    }

    /**
     * The user replaced OL's Zoom link with a different one: from now on the
     * link is theirs, so the meeting syncs as a pasted link (OL retires its
     * Zoom meeting when that sync arrives).
     */
    public function updating(DealFollowUp $dealFollowUp): void
    {
        if (! $dealFollowUp->isDirty('meeting_link')
            || $dealFollowUp->getOriginal('meeting_provider') !== CalendarSyncService::PLATFORM_ZOOM
            || $dealFollowUp->isDirty('meeting_provider')) {
            return;
        }

        $before = trim((string) $dealFollowUp->getOriginal('meeting_link'));
        $after = trim((string) $dealFollowUp->meeting_link);

        if ($after !== '' && $after !== $before) {
            $dealFollowUp->meeting_provider = null;
            $dealFollowUp->meeting_id = null;
        }
    }

    /**
     * Handle the DealFollowUp "restored" event.
     */
    public function restored(DealFollowUp $dealFollowUp): void
    {
        //
    }

    /**
     * Handle the DealFollowUp "force deleted" event.
     */
    public function forceDeleted(DealFollowUp $dealFollowUp): void
    {
        //
    }

    private function shouldSkipMeetingNotification(DealFollowUp $dealFollowUp): bool
    {
        return isRunningInConsoleOrSeeding() || isSeedingData();
    }

    /**
     * Automation webhooks and calendar sync often patch link/metadata fields
     * immediately after create — those should not look like a user edit.
     */
    private function isIncidentalMeetingUpdate(DealFollowUp $dealFollowUp): bool
    {
        $incidentalFields = [
            'meeting_link',
            'meeting_id',
            'event_id',
            'zoho_calendar_event_uid',
            'zoho_calendar_sync_status',
            'last_updated_by',
            'updated_at',
        ];

        $meaningfulChanges = array_diff(
            array_keys($dealFollowUp->getChanges()),
            $incidentalFields
        );

        return $meaningfulChanges === [];
    }

    private function notifyMeetingActivity(DealFollowUp $dealFollowUp, DealActivityType $activityType): void
    {
        $deal = $this->resolveDealForFollowUp($dealFollowUp);
        if (! $deal) {
            return;
        }

        $meetingDateUtc = $dealFollowUp->next_follow_up_date
            ? $dealFollowUp->next_follow_up_date->copy()->utc()->toIso8601String()
            : null;

        $remark = $dealFollowUp->remark ?? match ($activityType) {
            DealActivityType::MEETING_SCHEDULED => 'Meeting scheduled',
            DealActivityType::MEETING_CANCELLED => 'Meeting cancelled',
            default => 'Follow-up updated',
        };

        $excludeUserId = user()?->id ?? ($dealFollowUp->added_by ? (int) $dealFollowUp->added_by : null);

        match ($activityType) {
            DealActivityType::MEETING_SCHEDULED => $this->notificationService->notifyMeetingScheduled(
                $deal,
                $remark,
                $meetingDateUtc,
                $dealFollowUp->id,
                $excludeUserId,
            ),
            DealActivityType::MEETING_CANCELLED => $this->notificationService->notifyMeetingCancelled(
                $deal,
                $remark,
                $meetingDateUtc,
                $dealFollowUp->id,
                $excludeUserId,
            ),
            DealActivityType::MEETING_UPDATED => $this->notificationService->notifyMeetingUpdated(
                $deal,
                $remark,
                $meetingDateUtc,
                $dealFollowUp->id,
                $excludeUserId,
            ),
            default => null,
        };
    }

    private function resolveDealForFollowUp(DealFollowUp $dealFollowUp): ?Deal
    {
        if (! $dealFollowUp->deal_id) {
            return null;
        }

        if ($dealFollowUp->relationLoaded('deal') && $dealFollowUp->deal) {
            return $dealFollowUp->deal;
        }

        return Deal::find($dealFollowUp->deal_id);
    }
}
