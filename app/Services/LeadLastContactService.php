<?php

namespace App\Services;

use App\Enums\MeetingAttendanceOutcome;
use App\Models\CrmEvent;
use App\Models\CrmEventType;
use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Services\Visibility\Ability;
use App\Services\Visibility\DealAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * When a lead was last really contacted, read from the call / email / WhatsApp events already on the CRM
 * timeline (no second source of truth), plus meetings whose logged outcome shows we spoke with the lead
 * (attended, partially attended, or rescheduled, which takes a conversation to arrange). Notes, tasks,
 * unconfirmed / no-show / cancelled meetings, status edits and system events never count.
 *
 * Two clocks, because direction matters:
 *  - "out": the last time someone on our side reached out (a call placed, an email or WhatsApp message sent,
 *    a meeting held or rescheduled);
 *  - "in": the last time the lead reached us (an inbound call, email or WhatsApp message).
 * A lead is "waiting on us" when its last contact from them is newer than our last outreach.
 *
 * Events on the lead and on its deals both count (a call logged against a deal is still a call to the person).
 * Behind crm.lead-last-contacted: callers check the flag.
 */
class LeadLastContactService
{
    public const FLAG = 'crm.lead-last-contacted';

    /** Days shown in the Leads list strip and on the lead page card. */
    public const LIST_DAYS = 14;

    public const PAGE_DAYS = 30;

    private const OUT_SLUGS = ['email_sent' => 'email', 'whatsapp_message_sent' => 'whatsapp'];

    private const IN_SLUGS = ['email_received' => 'email', 'whatsapp_message_received' => 'whatsapp'];

    /** Call outcomes; the direction column says who placed the call. Only call_ended is a conversation. */
    private const CALL_SLUGS = ['call_ended', 'call_missed', 'call_declined', 'call_voicemail', 'call_busy', 'call_failed'];

    /** Outcomes that are an attempt with no conversation. */
    private const CALL_TRIES = ['call_missed', 'call_declined', 'call_voicemail', 'call_busy', 'call_failed'];

    /** Slug given to a meeting that counts as contact; like call_ended, it is a conversation. */
    private const MEETING_SLUG = 'meeting_held';

    /** Logged meeting outcomes that mean we spoke with the lead. */
    private const MEETING_OUTCOMES = [
        MeetingAttendanceOutcome::Attended,
        MeetingAttendanceOutcome::Partial,
        MeetingAttendanceOutcome::Rescheduled,
    ];

    /**
     * @param  array<int, int>  $leadIds
     * @return array<int, array{at: ?string, age_days: ?int, channel: ?string, direction: ?string, last_out_at: ?string, last_in_at: ?string, waiting_on_us: bool, tries_since: int, rhythm: array<int, int>}>
     *                                                                                                                                                                         keyed by lead id; every id asked for is present
     */
    public function forLeads(array $leadIds, int $days = self::LIST_DAYS, ?CarbonImmutable $now = null, ?array $dealToLead = null): array
    {
        $leadIds = array_values(array_unique(array_map('intval', $leadIds)));
        $now ??= CarbonImmutable::now();
        $out = [];
        foreach ($leadIds as $id) {
            $out[$id] = $this->empty($days);
        }
        if ($leadIds === []) {
            return $out;
        }

        // model id => lead id, for the lead itself and for each of its deals.
        $dealToLead ??= $this->visibleDeals($leadIds);

        $since = $now->startOfDay()->subDays($days - 1);
        $meetings = $this->meetings($leadIds, $dealToLead, $now);
        $rows = $this->rows(Lead::class, $leadIds, $since)
            ->merge($dealToLead === [] ? [] : $this->rows(Deal::class, array_keys($dealToLead), $since))
            ->merge($meetings->filter(fn ($m) => strtotime($m['occurred_at']) >= $since->getTimestamp())->values());

        $lastOut = $this->latest(Lead::class, $leadIds, 'out', $dealToLead);
        $lastIn = $this->latest(Lead::class, $leadIds, 'in', $dealToLead);

        // A meeting newer than every call / email / WhatsApp outreach is the last contact; remember which
        // leads that is true for, so their channel reads "meeting" even when it falls outside the rhythm window.
        $meetingIsLast = [];
        foreach ($meetings as $meeting) {
            $leadId = (int) $meeting['model_id'];
            if (! isset($lastOut[$leadId]) || strtotime($meeting['occurred_at']) > strtotime($lastOut[$leadId])) {
                $lastOut[$leadId] = $meeting['occurred_at'];
                $meetingIsLast[$leadId] = true;
            }
        }

        foreach ($out as $leadId => &$row) {
            $row['last_out_at'] = $lastOut[$leadId] ?? null;
            $row['last_in_at'] = $lastIn[$leadId] ?? null;
            $row['waiting_on_us'] = $row['last_in_at'] !== null
                && ($row['last_out_at'] === null || strtotime($row['last_in_at']) > strtotime($row['last_out_at']));
            // The headline "Last contacted" is our own last outreach; with none, nothing yet.
            $row['at'] = $row['last_out_at'];
            // Whole calendar days in the app timezone, the same one the rhythm cells are bucketed in, so the
            // age can't disagree with the cells for a viewer in another timezone.
            $tz = config('app.timezone');
            $row['age_days'] = $row['at'] === null ? null : max(0, (int) CarbonImmutable::parse($row['at'])
                ->setTimezone($tz)->startOfDay()->diffInDays($now->setTimezone($tz)->startOfDay(), false));
        }
        unset($row);

        $byLead = [];
        foreach ($rows as $event) {
            $leadId = $event['model_type'] === Lead::class
                ? (int) $event['model_id']
                : ($dealToLead[(int) $event['model_id']] ?? null);
            if ($leadId === null || ! isset($out[$leadId])) {
                continue;
            }
            $byLead[$leadId][] = $event;
        }

        foreach ($byLead as $leadId => $events) {
            // By time, not by string: meetings and timeline events can carry different UTC offsets.
            usort($events, fn ($a, $b) => strtotime($b['occurred_at']) <=> strtotime($a['occurred_at']));
            $out[$leadId] = $this->fold($out[$leadId], $events, $since, $days);
        }

        foreach ($meetingIsLast as $leadId => $_) {
            if (isset($out[$leadId]) && $out[$leadId]['channel'] === null) {
                $out[$leadId]['channel'] = 'meeting';
                $out[$leadId]['direction'] = 'outbound';
            }
        }

        return $out;
    }

    public static function enabled(): bool
    {
        return \App\Support\FeatureFlags::enabled(self::FLAG);
    }

    /** One lead, for the lead page: a 30-day rhythm and the last outreach with its channel and direction. */
    public function forLead(int $leadId, int $days = self::PAGE_DAYS, ?CarbonImmutable $now = null): array
    {
        $dealToLead = $this->visibleDeals([$leadId]);
        $row = $this->forLeads([$leadId], $days, $now, $dealToLead)[$leadId];

        // The last outreach can be older than the rhythm window: look up its channel on its own.
        if ($row['at'] !== null && $row['channel'] === null) {
            $dealIds = array_keys($dealToLead);
            $types = $this->typeSlugs();
            $query = CrmEvent::query()
                ->whereIn('event_type_id', array_keys($types) ?: [0])
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('model_type', Lead::class)->where('model_id', $leadId))
                    ->orWhere(fn ($q) => $q->where('model_type', Deal::class)->whereIn('model_id', $dealIds ?: [0])));
            $this->whereSide($query, 'out');
            $latest = $query->orderByDesc('occurred_at')->first(['event_type_id']);
            if ($latest) {
                $row['channel'] = $this->channel($types[(int) $latest->event_type_id]);
                $row['direction'] = 'outbound';
            }
        }

        return $row;
    }

    /**
     * deal id => lead id for the lead's deals the viewer may see. A deal's calls and emails count for its
     * lead, but not for someone who could not open the deal themselves (same rule as the lead page's deals).
     *
     * @param  array<int, int>  $leadIds
     * @return array<int, int>
     */
    private function visibleDeals(array $leadIds): array
    {
        $user = user();
        $scope = $user?->permission('view_deals');
        if ($user === null || $scope === null || $scope === 'none') {
            return [];
        }

        // One id-only query, scoped the way the Deals list scopes it (DealAccess::applyOwned), instead of
        // loading every deal and checking each one.
        $query = Deal::query()->whereIn('lead_id', $leadIds);
        if ($scope === 'added') {
            $query->where('deals.added_by', $user->id);
        } elseif ($scope === 'owned') {
            DealAccess::applyOwned($query, $user, Ability::View);
        } elseif ($scope === 'both') {
            $query->where(function ($q) use ($user) {
                DealAccess::applyOwned($q, $user, Ability::View);
                $q->orWhere('deals.added_by', $user->id);
            });
        } elseif ($scope !== 'all') {
            // Unknown scope value: fail closed.
            return [];
        }

        return $query->pluck('lead_id', 'id')->map(fn ($id) => (int) $id)->all();
    }

    private function empty(int $days): array
    {
        return [
            'at' => null, 'age_days' => null, 'channel' => null, 'direction' => null,
            'last_out_at' => null, 'last_in_at' => null,
            'waiting_on_us' => false, 'tries_since' => 0,
            'rhythm' => array_fill(0, $days, 0),
        ];
    }

    /**
     * Recent contact events for rhythm, channel and tries, as plain arrays.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function rows(string $modelType, array $modelIds, CarbonImmutable $since)
    {
        $types = $this->typeSlugs();
        if ($types === []) {
            return collect();
        }

        return CrmEvent::query()
            ->where('model_type', $modelType)
            ->whereIn('model_id', $modelIds)
            ->where('occurred_at', '>=', $since)
            ->whereIn('event_type_id', array_keys($types))
            ->get(['model_type', 'model_id', 'event_type_id', 'direction', 'occurred_at'])
            // Plain rows from here on: an empty Eloquent collection stays Eloquent through map(), and merging
            // arrays into one then fails on getKey().
            ->toBase()
            ->map(function ($e) use ($types) {
                $slug = $types[(int) $e->event_type_id];
                $direction = $e->direction instanceof \BackedEnum ? $e->direction->value : $e->direction;

                return [
                    'model_type' => $e->model_type,
                    'model_id' => (int) $e->model_id,
                    'side' => $this->side($slug, $direction),
                    'slug' => $slug,
                    'channel' => $this->channel($slug),
                    'occurred_at' => $e->occurred_at->toIso8601String(),
                ];
            })
            ->filter(fn ($e) => $e['side'] !== null)
            ->values();
    }

    /**
     * Meetings on these leads (or their deals) whose logged outcome means we spoke with the lead, over all
     * time, shaped like the rows of rows(). Attended and partial meetings count at their start time. A
     * rescheduled meeting counts when the outcome was logged: the row's own date may since have moved to the
     * new slot, and the conversation that moved it happened no later than that. Nothing counts in the future.
     *
     * @param  array<int, int>  $leadIds
     * @param  array<int, int>  $dealToLead
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function meetings(array $leadIds, array $dealToLead, CarbonImmutable $now)
    {
        $outcomes = array_map(fn (MeetingAttendanceOutcome $o) => $o->value, self::MEETING_OUTCOMES);
        $leadSet = array_flip($leadIds);

        return DealFollowUp::query()
            ->whereIn('attendance_outcome', $outcomes)
            ->where(fn ($q) => $q->whereIn('lead_id', $leadIds)
                ->when($dealToLead !== [], fn ($q) => $q->orWhereIn('deal_id', array_keys($dealToLead))))
            ->get(['lead_id', 'deal_id', 'next_follow_up_date', 'attendance_outcome', 'attendance_outcome_logged_at'])
            ->toBase()
            ->map(function (DealFollowUp $meeting) use ($leadSet, $dealToLead, $now) {
                $leadId = $meeting->lead_id !== null && isset($leadSet[(int) $meeting->lead_id])
                    ? (int) $meeting->lead_id
                    : ($dealToLead[(int) $meeting->deal_id] ?? null);
                $at = $this->meetingContactAt($meeting, $now);
                if ($leadId === null || $at === null) {
                    return null;
                }

                return [
                    'model_type' => Lead::class,
                    'model_id' => $leadId,
                    'side' => 'out',
                    'slug' => self::MEETING_SLUG,
                    'channel' => 'meeting',
                    'occurred_at' => $at->toIso8601String(),
                ];
            })
            ->filter()
            ->values();
    }

    /** When a counted meeting was contact with the lead; null when that is unknown or still in the future. */
    private function meetingContactAt(DealFollowUp $meeting, CarbonImmutable $now): ?CarbonImmutable
    {
        $start = $meeting->next_follow_up_date?->toImmutable();
        $logged = $meeting->attendance_outcome_logged_at?->toImmutable();

        $at = $meeting->attendance_outcome === MeetingAttendanceOutcome::Rescheduled->value
            // Only the log time: the start may be the new slot, so with no log time it does not count.
            ? $logged
            // Attended or partial: the meeting itself, but never later than when the outcome was logged. A
            // reschedule moves the slot and keeps the old outcome, so a slot after the log time is not the
            // occurrence the outcome describes (and an outcome logged early is dated by its log time).
            : (($start !== null && $logged !== null) ? $start->min($logged) : ($start ?? $logged));

        if ($at === null) {
            return null;
        }

        return $at->greaterThan($now) ? null : $at;
    }

    /** @return array<int, string> contact event type id => slug, for the current company */
    private function typeSlugs(): array
    {
        // Event types are seeded once with no company (company_id NULL) and a company may add its own rows, as
        // CrmEventService::resolveEventType() reads them. The company scope alone would drop the shared ones
        // and show every lead as never contacted. Events may point at either row, so both count.
        $companyId = company()?->id;

        return CrmEventType::withoutGlobalScopes()
            ->whereIn('slug', $this->allSlugs())
            ->where(fn ($q) => $q->whereNull('company_id')->when($companyId, fn ($q) => $q->orWhere('company_id', $companyId)))
            ->pluck('slug', 'id')
            ->mapWithKeys(fn ($slug, $id) => [(int) $id => $slug])
            ->all();
    }

    /**
     * Latest event per lead on one side, over all time (so "last contacted 90 days ago" is still known).
     *
     * @return array<int, string> lead id => ISO time
     */
    private function latest(string $modelType, array $leadIds, string $side, array $dealToLead): array
    {
        $result = [];
        $take = function (string $type, array $ids, callable $toLead) use ($side, &$result) {
            if ($ids === []) {
                return;
            }
            $query = CrmEvent::query()
                ->where('model_type', $type)
                ->whereIn('model_id', $ids);
            $this->whereSide($query, $side)
                ->groupBy('model_id')
                ->select('model_id', DB::raw('MAX(occurred_at) as last_at'))
                ->get()
                ->each(function ($row) use ($toLead, &$result) {
                    $leadId = $toLead((int) $row->model_id);
                    $at = CarbonImmutable::parse($row->last_at, config('app.timezone'))->toIso8601String();
                    if ($leadId !== null && (! isset($result[$leadId]) || strtotime($at) > strtotime($result[$leadId]))) {
                        $result[$leadId] = $at;
                    }
                });
        };
        $take(Lead::class, $leadIds, fn (int $id) => $id);
        $take(Deal::class, array_keys($dealToLead), fn (int $id) => $dealToLead[$id] ?? null);

        return $result;
    }

    private function whereSide($query, string $side)
    {
        $types = $this->typeSlugs();
        $idsFor = fn (array $slugs) => array_map('intval', array_keys(array_filter($types, fn ($slug) => in_array($slug, $slugs, true))));
        $direct = $idsFor($side === 'out' ? array_keys(self::OUT_SLUGS) : array_keys(self::IN_SLUGS));
        $calls = $idsFor(self::CALL_SLUGS);
        $callDirection = $side === 'out' ? 'outbound' : 'inbound';

        // No matching event type yet: match nothing rather than everything.
        return $query->where(function ($q) use ($direct, $calls, $callDirection, $side) {
            $q->whereIn('event_type_id', $direct)
                ->orWhere(fn ($q) => $q->whereIn('event_type_id', $calls)
                    ->where(fn ($q) => $side === 'out'
                        // Same rule as side(): a call with no direction counts as ours.
                        ? $q->where('direction', $callDirection)->orWhereNull('direction')
                        : $q->where('direction', $callDirection)));
        });
    }

    /** @param  array<string, mixed>  $row */
    private function fold(array $row, array $events, CarbonImmutable $since, int $days): array
    {
        $tz = config('app.timezone');
        foreach ($events as $event) {
            $day = CarbonImmutable::parse($event['occurred_at'])->setTimezone($tz)->startOfDay();
            $index = (int) $since->setTimezone($tz)->startOfDay()->diffInDays($day, false);
            if ($index < 0 || $index >= $days) {
                continue;
            }
            // 1 = we reached out, 2 = they reached us; our outreach wins when both happen on one day.
            $value = $event['side'] === 'out' ? 1 : 2;
            if ($row['rhythm'][$index] === 0 || $value === 1) {
                $row['rhythm'][$index] = $value;
            }
        }

        // Channel and direction of our latest outreach (events are newest first).
        foreach ($events as $event) {
            if ($event['side'] === 'out' && $row['channel'] === null) {
                $row['channel'] = $event['channel'];
                $row['direction'] = 'outbound';
            }
        }

        // Unanswered call tries since the last real conversation (an answered call, or any inbound contact).
        $tries = 0;
        foreach ($events as $event) {
            // Only a conversation ends the run: an answered call, a meeting that counts, or anything inbound.
            // An email or WhatsApp message we sent is not a conversation, so it neither counts as a try nor
            // resets the count.
            if ($event['side'] === 'in' || $event['slug'] === 'call_ended' || $event['slug'] === self::MEETING_SLUG) {
                break;
            }
            if (in_array($event['slug'], self::CALL_TRIES, true) && $event['side'] === 'out') {
                $tries++;
            }
        }
        $row['tries_since'] = $tries;

        return $row;
    }

    /** 'out' or 'in' for the contact an event represents, null when it is not a contact. */
    private function side(string $slug, ?string $direction): ?string
    {
        if (isset(self::OUT_SLUGS[$slug])) {
            return 'out';
        }
        if (isset(self::IN_SLUGS[$slug])) {
            return 'in';
        }
        if (in_array($slug, self::CALL_SLUGS, true)) {
            // A call logged without a direction (the call provider sometimes omits it) is treated as ours:
            // dropping it would show a lead with recent calls as "never contacted".
            return $direction === 'inbound' ? 'in' : 'out';
        }

        return null;
    }

    private function channel(string $slug): string
    {
        return self::OUT_SLUGS[$slug] ?? self::IN_SLUGS[$slug] ?? 'call';
    }

    /** @return array<int, string> */
    private function allSlugs(): array
    {
        return array_merge(array_keys(self::OUT_SLUGS), array_keys(self::IN_SLUGS), self::CALL_SLUGS);
    }
}
