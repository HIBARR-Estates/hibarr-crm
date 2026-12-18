<?php

namespace App\Jobs;

use App\Models\DealFollowUp;
use App\Services\CalendarSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Removes the Zoom meeting (and its calendar mirror) of a cancelled CRM
 * meeting. If OL is still creating it, waits for the job to finish first, so
 * a meeting cancelled mid-creation is not left live in Zoom. The event uid is
 * cleared only once OL confirms the delete; a failed delete is retried.
 */
class CleanupCancelledZoomMeetingJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Pending creation: check again after this many seconds. */
    public const WAIT_SECONDS = 30;

    public int $tries = 10;
    public int $timeout = 30;

    /** Covers every retry and backoff, so a second dispatch is dropped. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $followUpId)
    {
    }

    /** One cleanup per meeting: the observer and the status poll can both dispatch. */
    public function uniqueId(): string
    {
        return (string) $this->followUpId;
    }

    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function handle(CalendarSyncService $syncService): void
    {
        $followUp = DealFollowUp::query()->find($this->followUpId);
        if (! $followUp || $followUp->status !== 'cancelled' || ! $followUp->added_by) {
            return;
        }

        $eventUid = $followUp->zoho_calendar_event_uid;

        if (! $eventUid && $followUp->zoho_calendar_job_id) {
            $status = $syncService->getJobStatus((string) $followUp->zoho_calendar_job_id);
            $olStatus = (string) ($status['status'] ?? '');

            if (in_array($olStatus, ['pending', 'queued', 'processing'], true)) {
                $this->release(self::WAIT_SECONDS);

                return;
            }

            if ($olStatus !== 'completed') {
                return; // Failed or unknown: nothing was created.
            }

            $eventUid = is_string($status['zohoEventId'] ?? null) ? $status['zohoEventId'] : null;
        }

        if (! $eventUid) {
            return;
        }

        if (! $syncService->deleteEvent((string) $eventUid, (int) $followUp->added_by)) {
            throw new RuntimeException('OL did not confirm the Zoom meeting delete; retrying.');
        }

        // Clear the job id too, so a later dispatch cannot re-derive the same
        // event from the job status and delete it a second time.
        $followUp->updateQuietly([
            'zoho_calendar_event_uid' => null,
            'zoho_calendar_job_id' => null,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('CleanupCancelledZoomMeetingJob exhausted retries', [
            'follow_up_id' => $this->followUpId,
            'error' => $exception->getMessage(),
        ]);
    }
}
