<?php

namespace App\Services;

use App\Jobs\SyncCalendarEventJob;
use App\Models\DealFollowUp;
use App\Support\FeatureFlags;
use Illuminate\Support\Facades\Log;

/**
 * Schedules OL / Zoho calendar sync after meeting data is fully persisted
 * (including automation webhook updates such as meeting_link).
 */
class CalendarSyncDispatcher
{
    /**
     * @param  int|null  $zoomUserId  Whose Zoom account OL creates a new Zoom
     *                                meeting with: the signed-in user saving
     *                                the meeting (default), never the host.
     */
    public function scheduleSync(DealFollowUp|int $followUp, ?int $zoomUserId = null): void
    {
        // Captured now, in the request: the job runs after the response.
        $zoomUserId ??= auth()->id() ? (int) auth()->id() : null;

        if (!FeatureFlags::enabled('integrations.zoho-calendar-sync')) {
            return;
        }

        $followUpId = $followUp instanceof DealFollowUp ? (int) $followUp->id : (int) $followUp;
        if ($followUpId <= 0) {
            return;
        }

        $model = $followUp instanceof DealFollowUp
            ? $followUp
            : DealFollowUp::query()->find($followUpId);

        if (!$model || !$model->added_by) {
            return;
        }

        // Quiet update — calendar bookkeeping must not fire DealFollowUpObserver
        // meeting-update notifications.
        $model->updateQuietly([
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
            'zoho_calendar_sync_error' => null,
        ]);

        Log::info('CalendarSyncDispatcher: scheduling calendar sync', [
            'follow_up_id' => $followUpId,
            'has_meeting_link' => !empty($model->meeting_link),
        ]);

        // Run after the HTTP response so OL enqueue never blocks the request.
        // Still same PHP process (no queue:work dependency) via afterResponse.
        // Bind Zoom creation authority to Zoom-managed saves only so a
        // non-Zoom save cannot lend its editor's Zoom account to a later edit.
        $jobZoomUserId = CalendarSyncService::platformFor($model) === CalendarSyncService::PLATFORM_ZOOM
            ? $zoomUserId
            : null;
        SyncCalendarEventJob::dispatch($followUpId, $jobZoomUserId)->afterResponse();
    }
}
