<?php

namespace App\Services;

use App\Models\DealFollowUp;
use App\Models\User;
use App\Scopes\ActiveScope;
use App\Scopes\CompanyScope;
use App\Support\FeatureFlags;
use App\Support\MeetingAttendeeResolver;
use App\Support\UserTimezone;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CalendarSyncService
{
    public const PLATFORM_ZOHO = 'zoho';
    public const PLATFORM_ZOOM = 'zoom';

    /** The Integrations Hub slug of a user's Zoho Calendar connection. */
    public const ZOHO_CALENDAR_SLUG = 'zoho-calendar';

    /** Gates creating CRM Zoom meetings through OL (HIB-2168). */
    public const ZOOM_MEETING_SYNC_FLAG = 'crm.zoom-meeting-sync';

    /**
     * OL may create a Zoom meeting for a CRM meeting with no pasted link: it
     * goes through calendar sync, so both flags must be on. Off: a Zoom
     * meeting needs a pasted link, as before.
     */
    public static function zoomSyncEnabled(): bool
    {
        return FeatureFlags::enabled('integrations.zoho-calendar-sync')
            && FeatureFlags::enabled(self::ZOOM_MEETING_SYNC_FLAG);
    }

    /** OL's event uid for a CRM meeting's Zoom meeting: deleting it removes that meeting. */
    public const ZOOM_EVENT_UID_PREFIX = 'zoom:';

    /**
     * Which OL platform syncs this meeting. A Zoom meeting with no pasted link,
     * or one whose link OL created (meeting_provider 'zoom' and the link still
     * the one OL returned), is created and kept up to date through the
     * organizer's connected Zoom account. Everything else, pasted or imported
     * Zoom links included, is a Zoho Calendar event as before.
     */
    public static function platformFor(DealFollowUp $followUp): string
    {
        return self::isZoomManaged($followUp) ? self::PLATFORM_ZOOM : self::PLATFORM_ZOHO;
    }

    public static function isZoomManaged(DealFollowUp $followUp): bool
    {
        if ($followUp->location !== 'zoom' || ! self::zoomSyncEnabled()) {
            return false;
        }

        $link = trim((string) ($followUp->meeting_link ?? ''));
        if ($link === '') {
            return true;
        }

        if ($followUp->meeting_provider !== self::PLATFORM_ZOOM) {
            return false;
        }

        // The user replaced OL's link with their own: theirs wins.
        $zoomMeetingId = trim((string) ($followUp->meeting_id ?? ''));

        return $zoomMeetingId !== '' && self::zoomMeetingIdFromLink($link) === $zoomMeetingId;
    }

    /**
     * The meeting id of a Zoom join link (`https://<sub>.zoom.us/j/<id>`, also
     * `/s/`, `/w/` and `/wc/join/`), or null for anything else. Compared whole,
     * so a different meeting whose id merely contains ours never matches.
     */
    public static function zoomMeetingIdFromLink(string $link): ?string
    {
        $host = strtolower((string) parse_url($link, PHP_URL_HOST));
        if ($host !== 'zoom.us' && ! str_ends_with($host, '.zoom.us')) {
            return null;
        }

        $path = (string) parse_url($link, PHP_URL_PATH);

        return preg_match('~^/(?:j|s|w|wc/join|wc)/(\d+)(?:/|$)~', $path, $m) ? $m[1] : null;
    }

    /**
     * Why the last enqueue/retry returned null — OL's own message when it
     * answered, so callers can show and persist the real reason.
     *
     * @var array{code: string, message: string}|null
     */
    private ?array $lastError = null;

    /**
     * @return array{code: string, message: string}|null
     */
    public function lastError(): ?array
    {
        return $this->lastError;
    }

    public function enqueueEvent(DealFollowUp $followUp, string $platform = self::PLATFORM_ZOHO, ?int $zoomUserId = null): ?string
    {
        $this->lastError = null;
        $payload = $this->buildPayload($followUp);
        // Zoom: whose own Zoom account creates a new meeting (who saved it).
        // creatorUserId stays the host, whose calendar gets the event.
        if ($platform === self::PLATFORM_ZOOM && $zoomUserId) {
            $payload['zoomUserId'] = $zoomUserId;
        }

        $attendeeEmails = $payload['attendeeEmails'] ?? [];
        Log::info('CalendarSyncService: enqueueing OL calendar event', [
            'follow_up_id' => $followUp->id,
            'platform' => $platform,
            'crm_meeting_url' => $payload['crmMeetingUrl'] ?? null,
            'attendee_count' => is_countable($attendeeEmails) ? count($attendeeEmails) : 0,
        ]);

        $response = $this->olRequest('POST', "/crm/events/{$platform}", $payload);
        if (! $response) {
            return null;
        }

        return $this->extractJobIdFromCreateLikeResponse($response, $followUp->id);
    }

    public function retryEvent(string $jobId): ?string
    {
        $this->lastError = null;
        $response = $this->olRequest(
            'POST',
            "/crm/events/jobs/{$jobId}/retry",
            []
        );

        if (! $response) {
            return null;
        }

        return $this->extractJobIdFromCreateLikeResponse($response, $jobId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getJobStatus(string $jobId): ?array
    {
        $response = $this->olRequest(
            'GET',
            "/crm/events/jobs/{$jobId}/status",
            []
        );

        if (! $response) {
            return null;
        }

        if (! $response->successful()) {
            Log::error('CalendarSyncService: OL status returned non-2xx', [
                'jobId' => $jobId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [
                '_httpStatus' => $response->status(),
                'error' => $response->json('data.error')
                    ?? ['code' => (string) $response->status(), 'message' => $response->json('message') ?? 'Status request failed'],
            ];
        }

        $data = $response->json('data');

        return is_array($data) ? $data : null;
    }

    public function deleteEvent(string $eventUid, int $creatorUserId): bool
    {
        $response = $this->olRequest(
            'DELETE',
            "/crm/events/{$eventUid}",
            ['creatorUserId' => $creatorUserId]
        );

        if (! $response) {
            return false;
        }

        // 204 No Content or any 2xx
        if ($response->successful() || $response->status() === 204) {
            return true;
        }

        // Already gone (or never mirrored): nothing left to delete, and a
        // retry cannot change that.
        if ($response->status() === 404) {
            Log::info('CalendarSyncService: OL delete found nothing to delete', [
                'eventUid' => $eventUid,
                'creatorUserId' => $creatorUserId,
            ]);

            return true;
        }

        Log::error('CalendarSyncService: OL delete returned non-2xx', [
            'eventUid' => $eventUid,
            'creatorUserId' => $creatorUserId,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        return false;
    }

    /**
     * A user's own Zoho Calendar events for a window.
     *
     * `GET {ol}/zoho/calendar` per the OL contract. The listing endpoint does
     * not document a user parameter the way the single-event ones do, so
     * `creatorUserId` is sent alongside the documented window/paging params:
     * if OL scopes by it, the caller gets their own calendar; if it ignores
     * it, nothing breaks. Worth confirming with OL before this is relied on
     * for anything but display.
     *
     * Returns the raw `data.result` rows, or null when the call fails — the
     * caller treats that as "no overlay", never as an error worth surfacing.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function listUserEvents(
        int $creatorUserId,
        Carbon $start,
        Carbon $end,
        int $limit = 100
    ): ?array {
        $response = $this->olRequest('GET', '/zoho/calendar', [
            'start' => $start->toIso8601String(),
            'end' => $end->toIso8601String(),
            'limit' => max(1, min(100, $limit)),
            'creatorUserId' => $creatorUserId,
        ]);

        if (! $response || ! $response->successful()) {
            Log::warning('CalendarSyncService: Zoho calendar listing unavailable', [
                'creatorUserId' => $creatorUserId,
                'status' => $response?->status(),
            ]);

            return null;
        }

        $result = $response->json('data.result');

        return is_array($result) ? $result : [];
    }

    /**
     * Can OL create the Zoom meeting for this CRM user (the meeting's
     * organizer)? True when Zoom meeting sync is on in OL and the user has
     * Zoom connected with the needed permissions. Null when OL could not be
     * asked: callers then keep the link optional and OL reports the problem
     * on the meeting, rather than blocking every Zoom meeting during an
     * outage. Cached briefly, as connecting Zoom takes a minute anyway.
     */
    /**
     * @param  bool  $fresh  Ask OL even if an answer is cached (and cache the
     *                       new one): used when a cached "no" may be stale.
     */
    public function zoomAutoCreateAvailable(int $crmUserId, bool $fresh = false): ?bool
    {
        $cached = $fresh ? null : Cache::get(self::zoomAvailabilityCacheKey($crmUserId));
        if (is_string($cached)) {
            return $cached === 'unknown' ? null : $cached === 'yes';
        }

        $integrations = $this->userIntegrations($crmUserId);
        $available = null;
        if ($integrations !== null) {
            $zoom = collect($integrations['integrations'] ?? [])
                ->firstWhere('slug', 'zoom-oauth');
            $available = ($integrations['zoomCrmMeetingSync'] ?? false) === true
                && is_array($zoom)
                && ($zoom['connected'] ?? false) === true
                && ($zoom['needsReauth'] ?? false) !== true;
        }

        Cache::put(
            self::zoomAvailabilityCacheKey($crmUserId),
            $available === null ? 'unknown' : ($available ? 'yes' : 'no'),
            now()->addSeconds($available === null ? 30 : 120),
        );

        return $available;
    }

    /**
     * The person's connection to each active OL integration
     * (GET /crm/events/integrations/{crmUserId}): `integrations` is a list of
     * {slug, name, connected, needsReauth}; `zoomCrmMeetingSync` says whether
     * OL creates Zoom meetings for CRM meetings. Null when OL could not say.
     *
     * @return array{zoomCrmMeetingSync?: bool, integrations?: list<array<string, mixed>>}|null
     */
    public function userIntegrations(int $crmUserId): ?array
    {
        $response = $this->olRequest('GET', "/crm/events/integrations/{$crmUserId}", [], 2);
        if (! $response || ! $response->successful()) {
            if ($response) {
                Log::warning('CalendarSyncService: OL user integrations returned non-2xx', [
                    'crmUserId' => $crmUserId,
                    'status' => $response->status(),
                ]);
            }

            return null;
        }

        $data = $response->json('data');

        return is_array($data) && is_array($data['integrations'] ?? null) ? $data : null;
    }

    /**
     * Whether the user has Zoho Calendar connected in the Integrations Hub.
     * Null when OL could not say: callers then sync as before rather than
     * silently dropping the event.
     */
    public function hasZohoCalendar(int $crmUserId): ?bool
    {
        // Only "connected" is cached, briefly: status polls then skip the OL
        // call, while a host who just connected Zoho Calendar is never kept
        // on a stale "not connected".
        $cacheKey = "calendar-sync:zoho-calendar-connected:{$crmUserId}";
        if (Cache::get($cacheKey) === true) {
            return true;
        }

        $integrations = $this->userIntegrations($crmUserId);
        if ($integrations === null) {
            return null;
        }

        $zohoCalendar = collect($integrations['integrations'] ?? [])
            ->firstWhere('slug', self::ZOHO_CALENDAR_SLUG);
        $connected = ($zohoCalendar['connected'] ?? false) === true;
        if ($connected) {
            Cache::put($cacheKey, true, now()->addMinute());
        }

        return $connected;
    }

    public static function zoomAvailabilityCacheKey(int $crmUserId): string
    {
        return "calendar-sync:zoom-availability:{$crmUserId}";
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function olRequest(string $method, string $path, array $payload, ?int $timeout = null): ?Response
    {
        $baseUrl = (string) config('services.ol.base_url', '');
        $apiKey = (string) config('services.ol.api_key', '');
        $timeout ??= (int) config('services.ol.timeout', 15);

        if ($baseUrl === '' || $apiKey === '') {
            Log::error('CalendarSyncService: OL config missing', [
                'base_url_set' => $baseUrl !== '',
                'api_key_set' => $apiKey !== '',
            ]);

            $this->lastError = ['code' => 'config', 'message' => 'Calendar sync is not configured.'];

            return null;
        }

        $url = rtrim($baseUrl, '/').$path;
        $method = strtoupper($method);

        try {
            $pending = Http::timeout($timeout)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-Api-Key' => $apiKey,
                    'Accept' => 'application/json',
                ]);

            return match ($method) {
                'GET' => $pending->get($url, $payload),
                'DELETE' => $pending->delete($url, $payload),
                'POST' => $pending->post($url, $payload),
                'PUT' => $pending->put($url, $payload),
                default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}"),
            };
        } catch (\Throwable $e) {
            Log::error('CalendarSyncService: OL request failed', [
                'method' => $method,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            $this->lastError = ['code' => 'network', 'message' => 'Could not reach the calendar service.'];

            return null;
        }
    }

    private function extractJobIdFromCreateLikeResponse(Response $response, string|int $context): ?string
    {
        if (! $response->successful()) {
            Log::error('CalendarSyncService: OL returned non-2xx', [
                'context' => $context,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $this->lastError = [
                'code' => (string) $response->status(),
                'message' => $this->olErrorMessage($response),
            ];

            return null;
        }

        $data = $response->json('data');
        $jobId = $data['jobId'] ?? null;

        if (! is_string($jobId) || trim($jobId) === '') {
            Log::warning('CalendarSyncService: OL response missing jobId', [
                'context' => $context,
                'data' => $data,
            ]);

            $this->lastError = [
                'code' => 'missing_job_id',
                'message' => 'The calendar service did not accept the event.',
            ];

            return null;
        }

        return $jobId;
    }

    /**
     * OL's message plus any per-field details, e.g.
     * `{"message":"Validation error.","data":{"error":[{"field":"timezone","message":"\"timezone\" is required"}]}}`
     * → `Validation error: "timezone" is required`.
     */
    private function olErrorMessage(Response $response): string
    {
        $message = $response->json('message');
        $message = is_string($message) && $message !== ''
            ? $message
            : "Calendar sync request failed ({$response->status()}).";

        $error = $response->json('data.error');
        $details = [];

        if (is_string($error) && $error !== '') {
            $details[] = $error;
        } elseif (is_array($error)) {
            foreach (array_is_list($error) ? $error : [$error] as $item) {
                if (is_array($item) && isset($item['message']) && is_string($item['message'])) {
                    $details[] = $item['message'];
                } elseif (is_string($item) && $item !== '') {
                    $details[] = $item;
                }
            }
        }

        return $details === []
            ? $message
            : rtrim($message, '.').': '.implode('; ', $details);
    }

    /**
     * OL payload contract for:
     * POST /v1/crm/events/{platform}
     *
     * @return array<string, mixed>
     */
    private function buildPayload(DealFollowUp $followUp): array
    {
        $followUp->loadMissing([
            'meetingType',
            'host' => fn ($query) => $query->withoutGlobalScope(\App\Scopes\ActiveScope::class),
            'lead' => fn ($query) => $query->withoutGlobalScope(CompanyScope::class),
            'deal' => fn ($query) => $query
                ->withoutGlobalScope(CompanyScope::class)
                ->with([
                    'contact' => fn ($contactQuery) => $contactQuery->withoutGlobalScope(CompanyScope::class),
                    'leadAgent.user' => fn ($userQuery) => $userQuery->withoutGlobalScope(\App\Scopes\ActiveScope::class),
                ]),
        ]);

        $attendeeEmails = MeetingAttendeeResolver::resolveAttendeeEmails($followUp);

        // Use main_app_url (.env APP_URL) — not config('app.url'), which middleware
        // may override per-request and is unrelated to which OL worker runs the job.
        $appBaseUrl = rtrim((string) config('app.main_app_url', config('app.url')), '/');

        // best-effort deep-link: deal page is a stable route in this CRM
        $crmMeetingUrl = $followUp->deal_id
            ? "{$appBaseUrl}/account/deals/{$followUp->deal_id}"
            : ($followUp->lead_id ? "{$appBaseUrl}/account/lead-contact/{$followUp->lead_id}" : null);

        // scheduledAt should be ISO-8601 UTC. next_follow_up_date is cast to datetime on the model.
        $scheduledAt = $followUp->next_follow_up_date instanceof Carbon
            ? $followUp->next_follow_up_date->toISOString()
            : now()->toISOString();

        return [
            'meetingId' => (string) $followUp->id,
            // The host is who's "in charge of" the meeting and is Zoho's
            // organizer — added_by is only who happened to click save, and
            // may be a different person (e.g. an assistant booking on the
            // host's behalf). MeetingAttendeeResolver falls back to added_by
            // when crm.meeting-host is off or the row predates host_id.
            'creatorUserId' => MeetingAttendeeResolver::organizerUserId($followUp),
            'title' => self::eventTitle($followUp),
            'scheduledAt' => $scheduledAt,
            'duration' => (int) ($followUp->duration ?? $followUp->getEffectiveDuration()),
            'description' => (string) ($followUp->remark ?? ''),
            'location' => (string) ($followUp->location ?? ''),
            'meetingLink' => (string) ($followUp->meeting_link ?? ''),
            'crmMeetingUrl' => $crmMeetingUrl,
            'attendeeEmails' => $attendeeEmails,
            'timezone' => $this->resolveMeetingTimezone($followUp),
            'createZohoMeeting' => false,
        ];
    }

    /**
     * "<meeting type> with <lead name>", as in the emailed invite
     * (MeetingIcsBuilder): the Zoho Calendar event and the Zoom meeting.
     */
    public static function eventTitle(DealFollowUp $followUp): string
    {
        $lead = $followUp->lead ?? $followUp->deal?->contact;
        $leadName = trim((string) ($followUp->deal?->client_name ?? $lead?->client_name ?? ''));
        $meetingTypeName = $followUp->meetingType?->name ?: 'Meeting';

        return $leadName !== '' ? "{$meetingTypeName} with {$leadName}" : $meetingTypeName;
    }

    /**
     * IANA timezone the event should be rendered in. scheduledAt stays UTC —
     * this only tells OL/Zoho which wall-clock zone to attach to it.
     *
     * The zone picked in the meeting form (stored on the row) wins. Rows
     * booked before that existed fall back to organizer → their company →
     * the meeting's deal/lead company → UTC, via {@see UserTimezone::resolve()}.
     */
    private function resolveMeetingTimezone(DealFollowUp $followUp): string
    {
        if (
            is_string($followUp->timezone)
            && in_array($followUp->timezone, \DateTimeZone::listIdentifiers(), true)
        ) {
            return $followUp->timezone;
        }

        $organizerId = MeetingAttendeeResolver::organizerUserId($followUp);

        $organizer = $organizerId
            ? User::query()
                ->withoutGlobalScope(ActiveScope::class)
                ->with('company')
                ->find($organizerId)
            : null;

        $company = $organizer?->company
            ?? $followUp->deal?->company
            ?? $followUp->lead?->company;

        return UserTimezone::resolve($organizer, $company);
    }
}
