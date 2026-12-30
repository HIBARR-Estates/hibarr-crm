<?php

namespace App\Http\Controllers;

use App\Helper\Reply;
use App\Models\DealFollowUp;
use App\Services\CalendarSyncService;
use App\Support\MeetingAttendeeResolver;
use App\Support\ZoomMeetingObligations;
use App\Support\FeatureFlags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CalendarSyncController extends AccountBaseController
{
    /**
     * Can OL create the Zoom meeting for this host (someone in the current
     * company)? The meeting form asks so it only requires a pasted Zoom link
     * when the answer is no. `canAutoCreate` is null when OL could not say.
     */
    public function zoomAvailability(Request $request, int $userId, CalendarSyncService $syncService): JsonResponse
    {
        // Only the signed-in user's own Zoom is asked about: it is the account
        // a meeting they save uses. Anyone else is a 404 (the answer would
        // reveal whether that person has Zoom connected).
        $this->assertSignedInUser($userId);

        // `fresh=1` (the form after the tab regains focus) skips the cached
        // answer, so connecting Zoom in another tab shows up at once.
        return response()->json([
            'canAutoCreate' => CalendarSyncService::zoomSyncEnabled()
                ? $syncService->zoomAutoCreateAvailable($userId, $request->boolean('fresh'))
                : false,
        ]);
    }

    protected function assertSignedInUser(int $userId): void
    {
        abort_unless($this->signedInUserId() === $userId, 404);
    }

    protected function signedInUserId(): ?int
    {
        $id = user()?->id;

        return $id ? (int) $id : null;
    }

    public function retry(DealFollowUp $followUp, CalendarSyncService $syncService): JsonResponse
    {
        $this->authorizeSyncAccess($followUp);

        return $this->markZoomWithoutCalendar($this->retrySync($followUp, $syncService), $followUp, $syncService);
    }

    private function retrySync(DealFollowUp $followUp, CalendarSyncService $syncService): JsonResponse
    {

        // A cancelled meeting is being cleaned up: a new sync job would create
        // what the cleanup removes (and race it for the stored ids).
        if ($followUp->status === 'cancelled') {
            return response()->json(
                Reply::error('This meeting is cancelled, so it is not synced.', 'calendar_sync_cancelled', $this->syncData($followUp)),
                422
            );
        }

        // Nothing to retry into: the host has no Zoho Calendar connected.
        if ($this->hostHasNoZohoCalendar($followUp, $syncService)) {
            return $this->noZohoCalendarResponse($followUp);
        }

        $jobId = $followUp->zoho_calendar_job_id;
        $platform = CalendarSyncService::platformFor($followUp);

        // crm.zoom-meeting-sync off: no new Zoom work, retries included. A
        // linkless Zoom meeting would retry its old Zoom job by id.
        // No job id (the first enqueue failed) is refused too, or the meeting
        // would go out as a plain calendar event without its Zoom link.
        if ($followUp->location === CalendarSyncService::PLATFORM_ZOOM
            && ! CalendarSyncService::zoomSyncEnabled()
            && (trim((string) $followUp->meeting_link) === ''
                || $followUp->meeting_provider === CalendarSyncService::PLATFORM_ZOOM)) {
            $hint = trim((string) $followUp->meeting_link) === ''
                ? ' Paste a Zoom link to sync it.'
                : ' Ask an admin to turn Zoom meeting sync back on, then retry.';

            return response()->json(
                Reply::error('Zoom meeting sync is turned off, so this meeting cannot be retried.'.$hint, 'calendar_sync_zoom_off', $this->syncData($followUp)),
                422
            );
        }

        // Same handoff as SyncCalendarEventJob: the duty is recorded before
        // OL is asked, and a cancel or delete that lands meanwhile is handed
        // to the cleanup once OL answers.
        if ($platform === CalendarSyncService::PLATFORM_ZOOM) {
            ZoomMeetingObligations::record($followUp);
        }

        // The OL create/retry calls are made here so the UI can immediately
        // receive the new jobId (or OL's actual error when it's rejected).
        // When no OL job exists yet, pass the signed-in user so OL can create
        // the Zoom meeting under their account (same rule as the dispatcher).
        $newJobId = $jobId
            ? $syncService->retryEvent((string) $jobId)
            : $syncService->enqueueEvent($followUp, $platform, $this->signedInUserId());

        if ($platform === CalendarSyncService::PLATFORM_ZOOM) {
            ZoomMeetingObligations::handOffIfGone($followUp->id);
        }

        if ($newJobId) {
            // Quiet — calendar bookkeeping must not fire meeting-update notifications.
            $followUp->updateQuietly([
                'zoho_calendar_job_id' => $newJobId,
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
                'zoho_calendar_event_uid' => null,
                'zoho_calendar_sync_error' => null,
            ]);

            return response()->json(Reply::successWithData('Calendar sync updated', [
                'data' => $this->syncData($followUp),
            ]));
        }

        $error = $syncService->lastError()
            ?? ['code' => 'sync_failed', 'message' => 'Calendar sync failed.'];

        // Only OL confirming the job doesn't exist (404) retires its id. A
        // network/config failure or any other ambiguous result keeps it, so
        // the next status poll or retry can still reach that job.
        $jobConfirmedMissing = ($error['code'] ?? null) === '404';

        $followUp->updateQuietly([
            'zoho_calendar_job_id' => $jobId && ! $jobConfirmedMissing ? $jobId : null,
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
            'zoho_calendar_sync_error' => $error['message'],
        ]);

        // A failure status, not 200 — a rejected sync must not read as a
        // successful request in the browser.
        return response()->json(
            Reply::error($error['message'], 'calendar_sync_failed', $this->syncData($followUp, $error)),
            422
        );
    }

    public function status(DealFollowUp $followUp, CalendarSyncService $syncService): JsonResponse
    {
        $this->authorizeSyncAccess($followUp);

        return $this->markZoomWithoutCalendar($this->syncStatus($followUp, $syncService), $followUp, $syncService);
    }

    private function syncStatus(DealFollowUp $followUp, CalendarSyncService $syncService): JsonResponse
    {
        $jobId = $followUp->zoho_calendar_job_id;

        // The host has no Zoho Calendar: there is no sync to report, so the
        // meeting shows no "sync failed" or "syncing" state at all. Only
        // without an OL job: a job's own result is what counts (and its id
        // must not be lost while it may still run).
        if (! $jobId && $this->hostHasNoZohoCalendar($followUp, $syncService)) {
            return $this->noZohoCalendarResponse($followUp);
        }

        if (! $jobId) {
            // No OL job: either the sync dispatched after the save hasn't run
            // yet (pending), or OL rejected it outright (failed + stored reason).
            return $this->statusResponse($followUp, $this->storedError($followUp));
        }

        $data = $syncService->getJobStatus((string) $jobId);

        if ($data === null) {
            return $this->statusResponse(
                $followUp,
                $this->storedError($followUp),
                $followUp->zoho_calendar_sync_status ?? DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING
            );
        }

        $httpStatus = $data['_httpStatus'] ?? null;
        unset($data['_httpStatus']);

        if ($httpStatus === 404) {
            $error = is_array($data['error'] ?? null) && isset($data['error']['message'])
                ? ['code' => (string) ($data['error']['code'] ?? '404'), 'message' => (string) $data['error']['message']]
                : ['code' => '404', 'message' => 'Calendar job or linked profile not found'];

            $this->markFailed($followUp, $error);

            return $this->statusResponse($followUp, $error);
        }

        $olStatus = (string) ($data['status'] ?? '');
        $error = $this->normalizeError($data['error'] ?? null);

        if ($olStatus === 'failed' || $error !== null) {
            $error ??= ['code' => 'failed', 'message' => 'Calendar sync failed.'];
            $this->markFailed($followUp, $error);

            return $this->statusResponse($followUp, $error);
        }

        if ($olStatus === 'completed') {
            $eventUid = $data['zohoEventId'] ?? null;
            $zoomFields = $this->zoomMeetingFields($data, $followUp);

            // Writes are guarded against the stored row, not the copy loaded
            // before the OL call: only for this job (a retry may have replaced
            // it), and the Zoom link only onto a live meeting whose link is
            // still empty or already this one (never over a pasted link).
            $sameJob = fn () => DealFollowUp::query()
                ->whereKey($followUp->id)
                ->where('zoho_calendar_job_id', $jobId);

            $sameJob()->update([
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_SYNCED,
                'zoho_calendar_sync_error' => null,
                'zoho_calendar_event_uid' => is_string($eventUid) && $eventUid !== ''
                    ? $eventUid
                    : $followUp->zoho_calendar_event_uid,
            ]);

            if ($zoomFields !== []) {
                $attached = $sameJob()
                    ->where('location', 'zoom')
                    ->where('status', '!=', 'cancelled')
                    ->where(fn ($q) => $q->whereNull('meeting_link')
                        ->orWhere('meeting_link', '')
                        ->orWhere('meeting_link', $zoomFields['meeting_link']))
                    ->update($zoomFields);

                // Cancelled while OL was still creating the Zoom meeting: it
                // is not attached, and the cleanup job removes it from Zoom.
                if (! $attached && DealFollowUp::query()->whereKey($followUp->id)->value('status') === 'cancelled') {
                    ZoomMeetingObligations::dispatchCleanup($followUp->id);
                }
            }

            $followUp->refresh();

            return $this->statusResponse($followUp, null);
        }

        // Only an explicitly pending OL job moves the row to pending. Anything
        // else (processing, unknown, empty) leaves the stored status — and a
        // stored failure's reason — untouched.
        if (in_array($olStatus, ['pending', 'queued'], true)) {
            $followUp->updateQuietly([
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
            ]);

            return $this->statusResponse($followUp, null);
        }

        return $this->statusResponse(
            $followUp,
            $this->storedError($followUp),
            $followUp->zoho_calendar_sync_status ?? DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING
        );
    }

    /**
     * The meeting's creator or host (the Zoho organizer whose calendar this
     * is), and only while calendar sync is switched on.
     */
    private function authorizeSyncAccess(DealFollowUp $followUp): void
    {
        $userId = (int) user()->id;

        abort_403($userId !== (int) $followUp->added_by && $userId !== (int) $followUp->host_id);
        abort_403(! FeatureFlags::enabled('integrations.zoho-calendar-sync'));
    }

    /**
     * @param  array{code: string, message: string}  $error
     */
    private function markFailed(DealFollowUp $followUp, array $error): void
    {
        $followUp->updateQuietly([
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
            'zoho_calendar_sync_error' => $error['message'],
        ]);
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private function storedError(DealFollowUp $followUp): ?array
    {
        if ($followUp->zoho_calendar_sync_status !== DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED) {
            return null;
        }

        return [
            'code' => 'sync_failed',
            'message' => $followUp->zoho_calendar_sync_error ?: 'Calendar sync failed.',
        ];
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private function normalizeError(mixed $error): ?array
    {
        if (is_string($error) && $error !== '') {
            return ['code' => 'error', 'message' => $error];
        }

        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return ['code' => (string) ($error['code'] ?? 'error'), 'message' => $error['message']];
        }

        return null;
    }

    /**
     * @param  array{code: string, message: string}|null  $error
     * @return array<string, mixed>
     */
    private function syncData(DealFollowUp $followUp, ?array $error = null): array
    {
        return [
            'jobId' => $followUp->zoho_calendar_job_id,
            'syncStatus' => $followUp->zoho_calendar_sync_status,
            'eventUid' => $followUp->zoho_calendar_event_uid,
            // Lets the open page show the Zoom link OL just created.
            'meetingLink' => $followUp->meeting_link ?: null,
            'error' => $error,
        ];
    }

    /**
     * @param  array{code: string, message: string}|null  $error
     */
    /**
     * A Zoom meeting OL created: keep its join link and Zoom meeting id, so
     * the meeting shows "Join" and later saves keep syncing through Zoom.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function zoomMeetingFields(array $data, DealFollowUp $followUp): array
    {
        $joinUrl = $data['joinUrl'] ?? null;
        $zoomMeetingId = $data['externalMeetingId'] ?? null;

        // Not gated on crm.zoom-meeting-sync: a Zoom job the CRM already sent
        // must still deliver its link, even if the flag was turned off since.
        if (($data['platform'] ?? null) !== CalendarSyncService::PLATFORM_ZOOM
            || ! is_string($joinUrl) || ! self::isSafeJoinUrl($joinUrl)
            || ! is_scalar($zoomMeetingId) || (string) $zoomMeetingId === '') {
            return [];
        }

        // The user pasted their own link while OL was creating the meeting:
        // theirs wins (see CalendarSyncService::isZoomManaged).
        $currentLink = trim((string) $followUp->meeting_link);
        if ($currentLink !== '' && $currentLink !== $joinUrl) {
            return [];
        }

        return [
            'meeting_link' => $joinUrl,
            'meeting_id' => (string) $zoomMeetingId,
            'meeting_provider' => CalendarSyncService::PLATFORM_ZOOM,
        ];
    }

    /** Same bar as user input (`url`), and https only: it is rendered as a Join link. */
    private static function isSafeJoinUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    /**
     * A plain calendar meeting (not a Zoom meeting OL creates) that is not
     * synced yet, whose host has no Zoho Calendar connected. False when OL
     * could not say, so a real failure is never hidden.
     */
    private function hostHasNoZohoCalendar(DealFollowUp $followUp, CalendarSyncService $syncService): bool
    {
        if (self::hasZoomWork($followUp)
            || $followUp->zoho_calendar_sync_status === DealFollowUp::ZOHO_CALENDAR_SYNC_SYNCED) {
            return false;
        }

        $organizerId = MeetingAttendeeResolver::organizerUserId($followUp);

        return $organizerId !== null && $syncService->hasZohoCalendar($organizerId) === false;
    }

    /**
     * A Zoom meeting OL creates or created, whatever crm.zoom-meeting-sync
     * says now (platformFor follows the flag): its job delivers the join
     * link, so it is never treated as a plain calendar event here.
     */
    private static function hasZoomWork(DealFollowUp $followUp): bool
    {
        return $followUp->location === CalendarSyncService::PLATFORM_ZOOM
            && (trim((string) $followUp->meeting_link) === ''
                || $followUp->meeting_provider === CalendarSyncService::PLATFORM_ZOOM);
    }

    /**
     * A Zoom meeting whose host has no Zoho Calendar: its OL job still runs
     * (it creates the Zoom meeting and delivers the join link), but nothing
     * goes to a calendar. The answer says so, and the page then shows no
     * calendar sync, as for any other meeting without Zoho Calendar. The
     * job's state is kept: a failed Zoom meeting is still shown, as such.
     */
    private function markZoomWithoutCalendar(JsonResponse $response, DealFollowUp $followUp, CalendarSyncService $syncService): JsonResponse
    {
        $payload = $response->getData(true);
        // A cancelled meeting is being cleaned up: OL is not asked anything.
        if ($followUp->status === 'cancelled'
            || ! self::hasZoomWork($followUp) || ! is_array($payload['data'] ?? null)
            || array_key_exists('zohoCalendarConnected', $payload['data'])) {
            return $response;
        }

        $organizerId = MeetingAttendeeResolver::organizerUserId($followUp);
        if ($organizerId === null || $syncService->hasZohoCalendar($organizerId) !== false) {
            return $response;
        }

        $payload['data']['zohoCalendarConnected'] = false;

        return $response->setData($payload);
    }

    /** Clears a stale "pending" or "failed" state and tells the page to hide the row. */
    private function noZohoCalendarResponse(DealFollowUp $followUp): JsonResponse
    {
        // A sync saved since the model was loaded is reported, not cleared.
        if (! $followUp->clearZohoCalendarSyncIfUnchanged()) {
            return $this->statusResponse($followUp, $this->storedError($followUp));
        }

        $data = $this->syncData($followUp);
        $data['zohoCalendarConnected'] = false;

        return response()->json(Reply::successWithData('Calendar sync status', ['data' => $data]));
    }

    private function statusResponse(DealFollowUp $followUp, ?array $error, ?string $syncStatus = null): JsonResponse
    {
        $data = $this->syncData($followUp, $error);
        if ($syncStatus !== null) {
            $data['syncStatus'] = $syncStatus;
        }

        return response()->json(Reply::successWithData('Calendar sync status', ['data' => $data]));
    }
}
