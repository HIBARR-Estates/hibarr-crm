<?php

namespace App\Jobs;

use App\Models\DealFollowUp;
use App\Services\CalendarSyncService;
use App\Support\ZoomMeetingObligations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Removes the Zoom meeting OL keeps for a cancelled or deleted CRM meeting,
 * with its calendar mirror (HIB-2168).
 *
 * OL keeps one Zoom meeting per CRM meeting and deletes it through the
 * `zoom:{followUpId}` uid. It also records the delete when the create is
 * still queued or running, so that create backs off or removes what it made;
 * this job therefore never waits on OL's job status. It needs only the
 * follow-up id and the organizer recorded with the duty
 * ({@see ZoomMeetingObligations}), so it works after the row is deleted.
 *
 * Not unique: the DELETE is idempotent, and a dropped duplicate dispatch
 * (from the delete observer while another run is in flight) must never be
 * the one that mattered.
 */
class CleanupCancelledZoomMeetingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Keep retrying a failed DELETE for this long, not a fixed count. */
    public const RETRY_HOURS = 6;

    public int $timeout = 30;

    public function __construct(
        public readonly int $followUpId,
        public readonly int $organizerUserId,
    ) {
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(self::RETRY_HOURS);
    }

    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function handle(CalendarSyncService $syncService): void
    {
        $startedAt = Carbon::now();
        $followUp = DealFollowUp::query()->find($this->followUpId);

        // Only a row that still exists and is active stops the cleanup: a
        // reinstated meeting keeps its Zoom meeting. A missing row is a delete.
        if ($followUp && $followUp->status !== 'cancelled') {
            return;
        }

        // The sync generation the delete applies to: a newer job id stored
        // meanwhile (Retry sync after reinstating) is left alone below.
        $generation = $followUp?->zoho_calendar_job_id;

        if (! $syncService->deleteEvent(CalendarSyncService::ZOOM_EVENT_UID_PREFIX.$this->followUpId, $this->organizerUserId)) {
            throw new RuntimeException('OL did not confirm the Zoom meeting delete; retrying.');
        }

        ZoomMeetingObligations::settle($this->followUpId, $startedAt);

        if ($followUp) {
            $this->forgetDeletedMeeting($generation);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('CleanupCancelledZoomMeetingJob exhausted retries; the Zoom meeting may still exist', [
            'follow_up_id' => $this->followUpId,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * The row must not keep pointing at the Zoom meeting OL just deleted: a
     * meeting restored later would show a dead Join link. Only OL's own link
     * is cleared (a pasted link is the user's), and only while the row still
     * holds the generation this job deleted.
     *
     * Reinstated while the DELETE was in flight: the meeting is active again
     * but its Zoom meeting is gone, so request a fresh one. OL creates it
     * because the request postdates the delete.
     */
    private function forgetDeletedMeeting(?string $generation): void
    {
        $reset = [
            'meeting_link' => '',
            'meeting_id' => null,
            'meeting_provider' => null,
            'zoho_calendar_event_uid' => null,
            'zoho_calendar_job_id' => null,
        ];

        $cleared = DealFollowUp::query()
            ->whereKey($this->followUpId)
            ->where(fn ($q) => $generation === null
                ? $q->whereNull('zoho_calendar_job_id')
                : $q->where('zoho_calendar_job_id', $generation))
            ->where(fn ($q) => $q->where('meeting_provider', CalendarSyncService::PLATFORM_ZOOM)
                ->orWhereNull('meeting_link')
                ->orWhere('meeting_link', ''))
            ->update($reset);

        if (! $cleared) {
            return;
        }

        $followUp = DealFollowUp::query()->find($this->followUpId);
        if ($followUp && $followUp->status !== 'cancelled' && $followUp->location === 'zoom') {
            // Use the user who saved the reinstatement (never the host in
            // organizerUserId) so OL can recreate the Zoom meeting under their
            // own Zoom account. When no saving user was recorded, fail visibly
            // so the UI offers Retry sync instead of dispatching an update-only
            // job that OL would reject.
            $zoomUserId = $followUp->last_updated_by ? (int) $followUp->last_updated_by : null;
            if (! $zoomUserId) {
                $followUp->updateQuietly([
                    'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
                    'zoho_calendar_sync_error' => 'No Zoom account to recreate this meeting with. Click Retry sync while signed in, or paste a Zoom link.',
                ]);

                return;
            }

            $followUp->updateQuietly([
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
                'zoho_calendar_sync_error' => null,
            ]);
            SyncCalendarEventJob::dispatch($followUp->id, $zoomUserId);
        }
    }
}
