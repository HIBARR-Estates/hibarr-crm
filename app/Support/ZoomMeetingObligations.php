<?php

namespace App\Support;

use App\Jobs\CleanupCancelledZoomMeetingJob;
use App\Models\DealFollowUp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The CRM's duty to remove Zoom meetings it asked OL to create (HIB-2168).
 *
 * OL keeps one Zoom meeting per CRM meeting, deleted with the `zoom:{id}`
 * event uid. The duty is recorded before every Zoom enqueue, in its own
 * table, so it does not depend on the follow-up row's editable link or on
 * the row still existing:
 *
 * - cancel or delete: the observer dispatches cleanup if a duty exists;
 * - a cancel or delete racing the enqueue: the enqueuing code re-reads the
 *   row after OL answers ({@see handOffIfGone}). The duty is written before
 *   that call and the cancel/delete before its observer reads, so whichever
 *   runs last sees the other.
 */
class ZoomMeetingObligations
{
    private const TABLE = 'zoom_meeting_obligations';

    public static function record(DealFollowUp $followUp): void
    {
        $organizer = MeetingAttendeeResolver::organizerUserId($followUp);
        if (! $organizer) {
            return;
        }

        $now = Carbon::now();
        DB::table(self::TABLE)->upsert(
            [[
                'follow_up_id' => $followUp->id,
                'organizer_user_id' => (int) $organizer,
                'requested_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['follow_up_id'],
            ['organizer_user_id', 'requested_at', 'updated_at']
        );
    }

    public static function organizerFor(int $followUpId): ?int
    {
        $organizer = DB::table(self::TABLE)->where('follow_up_id', $followUpId)->value('organizer_user_id');

        return $organizer ? (int) $organizer : null;
    }

    /** Dispatch the cleanup if the CRM ever asked OL for a Zoom meeting here. */
    public static function dispatchCleanup(int $followUpId): bool
    {
        $organizer = self::organizerFor($followUpId);
        if (! $organizer) {
            return false;
        }

        CleanupCancelledZoomMeetingJob::dispatch($followUpId, $organizer);

        return true;
    }

    /** After a Zoom enqueue: the meeting was cancelled or deleted meanwhile. */
    public static function handOffIfGone(int $followUpId): void
    {
        $status = DealFollowUp::query()->whereKey($followUpId)->value('status');

        if ($status === null || $status === 'cancelled') {
            self::dispatchCleanup($followUpId);
        }
    }

    /** OL confirmed the delete: drop the duty unless a newer request was recorded. */
    public static function settle(int $followUpId, Carbon $startedAt): void
    {
        DB::table(self::TABLE)
            ->where('follow_up_id', $followUpId)
            ->where('requested_at', '<=', $startedAt)
            ->delete();
    }
}
