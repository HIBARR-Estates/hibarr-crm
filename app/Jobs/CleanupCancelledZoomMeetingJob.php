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
 * Removes the Zoom meeting (and its calendar mirror) of a cancelled or deleted
 * CRM meeting. If OL is still creating it, waits for the job to finish first,
 * so a meeting cancelled mid-creation is not left live in Zoom.
 *
 * The OL job id, event uid and creator are snapshotted at dispatch, so the
 * cleanup still runs when the follow-up row is deleted before it does. While
 * the row exists, its current values win and it must still be cancelled: a
 * reinstated meeting is never deleted, and one reinstated while the delete
 * was in flight gets a replacement meeting.
 */
class CleanupCancelledZoomMeetingJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Pending creation or OL unreachable: check again after this many seconds. */
    public const WAIT_SECONDS = 30;

    /** Keep trying (waits and failed deletes) for this long, not a fixed count. */
    public const RETRY_HOURS = 6;

    public int $timeout = 30;

    /** Covers the whole retry window, so a second dispatch is dropped. */
    public int $uniqueFor = self::RETRY_HOURS * 3600;

    public function __construct(
        public readonly int $followUpId,
        public readonly ?string $jobId = null,
        public readonly ?string $eventUid = null,
        public readonly ?int $creatorUserId = null,
    ) {
    }

    /** Snapshot of the remote work to clean up, taken from the row at dispatch. */
    public static function forFollowUp(DealFollowUp $followUp): self
    {
        return new self(
            $followUp->id,
            $followUp->zoho_calendar_job_id ? (string) $followUp->zoho_calendar_job_id : null,
            $followUp->zoho_calendar_event_uid ? (string) $followUp->zoho_calendar_event_uid : null,
            $followUp->added_by ? (int) $followUp->added_by : null,
        );
    }

    /** One cleanup per meeting: the observer, sync job and status poll can all dispatch. */
    public function uniqueId(): string
    {
        return (string) $this->followUpId;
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
        $followUp = DealFollowUp::query()->find($this->followUpId);

        if ($followUp && $followUp->status !== 'cancelled') {
            return; // Reinstated before cleanup ran.
        }

        $jobId = $followUp ? $followUp->zoho_calendar_job_id : $this->jobId;
        $eventUid = $followUp ? $followUp->zoho_calendar_event_uid : $this->eventUid;
        $creatorUserId = (int) ($followUp?->added_by ?? $this->creatorUserId);

        if (! $creatorUserId) {
            return;
        }

        if (! $eventUid && $jobId) {
            $status = $syncService->getJobStatus((string) $jobId);
            $httpStatus = $status['_httpStatus'] ?? null;

            // OL unreachable or erroring: the meeting may exist, so try again
            // rather than giving up. Only OL confirming the job is gone ends it.
            if ($status === null || ($httpStatus !== null && $httpStatus !== 404)) {
                $this->release(self::WAIT_SECONDS);

                return;
            }

            if ($httpStatus === 404) {
                return;
            }

            $olStatus = (string) ($status['status'] ?? '');

            if (in_array($olStatus, ['pending', 'queued', 'processing'], true)) {
                $this->release(self::WAIT_SECONDS);

                return;
            }

            if ($olStatus !== 'completed') {
                return; // Failed: nothing was created.
            }

            $eventUid = is_string($status['zohoEventId'] ?? null) ? $status['zohoEventId'] : null;
        }

        if (! $eventUid) {
            return;
        }

        // The user may have reinstated the meeting while OL answered.
        if ($followUp && $this->currentStatus() !== 'cancelled') {
            return;
        }

        if (! $syncService->deleteEvent((string) $eventUid, $creatorUserId)) {
            throw new RuntimeException('OL did not confirm the Zoom meeting delete; retrying.');
        }

        if (! $followUp) {
            return;
        }

        $this->clearDeletedIdentifiers($followUp, $jobId, $eventUid);
        $this->replaceIfReinstated();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('CleanupCancelledZoomMeetingJob exhausted retries', [
            'follow_up_id' => $this->followUpId,
            'error' => $exception->getMessage(),
        ]);
    }

    private function currentStatus(): ?string
    {
        return DealFollowUp::query()->whereKey($this->followUpId)->value('status');
    }

    /**
     * Clear the ids only while the row still holds the ones this job deleted,
     * so a newer sync job's id (Retry sync) is never erased.
     */
    private function clearDeletedIdentifiers(DealFollowUp $followUp, ?string $jobId, string $eventUid): void
    {
        DealFollowUp::query()
            ->whereKey($followUp->id)
            ->where(fn ($q) => $jobId === null
                ? $q->whereNull('zoho_calendar_job_id')
                : $q->where('zoho_calendar_job_id', $jobId))
            ->where(fn ($q) => $q->whereNull('zoho_calendar_event_uid')
                ->orWhere('zoho_calendar_event_uid', $eventUid))
            ->update([
                'zoho_calendar_event_uid' => null,
                'zoho_calendar_job_id' => null,
            ]);
    }

    /**
     * Reinstated while the delete was in flight: the Zoom meeting is gone, so
     * drop its link and create a replacement.
     */
    private function replaceIfReinstated(): void
    {
        $followUp = DealFollowUp::query()->find($this->followUpId);
        if (! $followUp || $followUp->status === 'cancelled' || ! CalendarSyncService::isZoomManaged($followUp)) {
            return;
        }

        $followUp->updateQuietly([
            'meeting_link' => '',
            'meeting_id' => null,
            'meeting_provider' => null,
            'zoho_calendar_event_uid' => null,
            'zoho_calendar_job_id' => null,
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
        ]);

        SyncCalendarEventJob::dispatch($followUp->id);
    }
}
