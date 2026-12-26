<?php

namespace App\Jobs;

use App\Models\DealFollowUp;
use App\Scopes\ActiveScope;
use App\Scopes\CompanyScope;
use App\Services\CalendarSyncService;
use App\Support\MeetingAttendeeResolver;
use App\Support\ZoomMeetingObligations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncCalendarEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** User-facing reason stored when the job throws; details go to the log. */
    private const FAILURE_REASON = 'Calendar sync failed. Please retry.';

    public int $tries = 3;
    public int $timeout = 30;

    /**
     * Non-promoted with a default so jobs serialized before this property
     * existed restore safely with null instead of an uninitialized-property error.
     */
    private ?int $zoomUserId = null;

    /**
     * @param  int|null  $zoomUserId  The user who saved the meeting: a new Zoom
     *                                meeting is created with their own Zoom
     *                                account (never the host's). Null when no one
     *                                was signed in: OL then only updates a Zoom
     *                                meeting that already exists.
     */
    public function __construct(
        private readonly int $followUpId,
        ?int $zoomUserId = null,
    ) {
        $this->zoomUserId = $zoomUserId;
    }

    public function handle(CalendarSyncService $syncService): void
    {
        $followUp = DealFollowUp::query()
            ->with([
                'meetingType',
                'lead' => fn ($query) => $query->withoutGlobalScope(CompanyScope::class),
                'deal' => fn ($query) => $query
                    ->withoutGlobalScope(CompanyScope::class)
                    ->with([
                        'contact' => fn ($contactQuery) => $contactQuery->withoutGlobalScope(CompanyScope::class),
                        'leadAgent.user' => fn ($userQuery) => $userQuery->withoutGlobalScope(ActiveScope::class),
                    ]),
            ])
            ->find($this->followUpId);

        if (!$followUp) {
            Log::warning('SyncCalendarEventJob: follow-up not found', [
                'follow_up_id' => $this->followUpId,
            ]);
            return;
        }

        // Cancelled before this job ran: creating the meeting would invite
        // the guests to something that is already off.
        if ($followUp->status === 'cancelled') {
            return;
        }

        $platform = CalendarSyncService::platformFor($followUp);

        // A plain calendar event goes only to the host's Zoho Calendar: when
        // they have none connected there is nothing to sync, so no job and no
        // "sync failed" on the meeting. Zoom meetings still go to OL, which
        // creates the Zoom meeting and skips the calendar copy itself.
        if ($platform !== CalendarSyncService::PLATFORM_ZOOM) {
            $organizerId = MeetingAttendeeResolver::organizerUserId($followUp);
            if ($organizerId && $syncService->hasZohoCalendar($organizerId) === false) {
                Log::info('SyncCalendarEventJob: host has no Zoho Calendar, skipping calendar sync', [
                    'follow_up_id' => $followUp->id,
                    'organizer_user_id' => $organizerId,
                ]);
                $followUp->updateQuietly([
                    'zoho_calendar_job_id' => null,
                    'zoho_calendar_sync_status' => null,
                    'zoho_calendar_sync_error' => null,
                ]);

                return;
            }
        }

        // Before OL is asked: from here on a cancel or delete knows the Zoom
        // meeting may exist (see ZoomMeetingObligations).
        if ($platform === CalendarSyncService::PLATFORM_ZOOM) {
            ZoomMeetingObligations::record($followUp);
        }

        try {
            $jobId = $syncService->enqueueEvent($followUp, $platform, $this->zoomUserId ?? null);

            if ($platform === CalendarSyncService::PLATFORM_ZOOM) {
                ZoomMeetingObligations::handOffIfGone($followUp->id);
            }

            if ($jobId) {
                $followUp->updateQuietly([
                    'zoho_calendar_job_id' => $jobId,
                    'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
                    'zoho_calendar_sync_error' => null,
                ]);
            } else {
                // Keep OL's reason — the meeting dialog shows it beside "Retry sync".
                $followUp->updateQuietly([
                    'zoho_calendar_job_id' => null,
                    'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
                    'zoho_calendar_sync_error' => $syncService->lastError()['message'] ?? 'Calendar sync failed.',
                ]);
            }
        } catch (Throwable $e) {
            Log::error('SyncCalendarEventJob failed', [
                'follow_up_id' => $this->followUpId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $followUp->updateQuietly([
                'zoho_calendar_job_id' => null,
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
                // Raw exception text is logged above, never shown to users.
                'zoho_calendar_sync_error' => self::FAILURE_REASON,
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        try {
            DealFollowUp::where('id', $this->followUpId)->update([
                'zoho_calendar_job_id' => null,
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
                // Raw exception text is logged below, never shown to users.
                'zoho_calendar_sync_error' => self::FAILURE_REASON,
            ]);
        } catch (Throwable $e) {
            Log::error('SyncCalendarEventJob.failed failed to persist', [
                'follow_up_id' => $this->followUpId,
                'error' => $e->getMessage(),
            ]);
        }

        Log::error('SyncCalendarEventJob exhausted retries', [
            'follow_up_id' => $this->followUpId,
            'error' => $exception->getMessage(),
        ]);
    }
}
