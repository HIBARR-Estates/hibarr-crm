<?php

namespace App\Services;

use App\Email\EmailFeature;
use App\Email\Enums\ReviewStatus;
use App\Enums\MeetingAttendanceOutcome;
use App\Models\CrmEvent;
use App\Models\CrmEventType;
use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * When a lead was last really contacted, read from the call / email / WhatsApp events already on the CRM
 * timeline (no second source of truth), plus meetings whose logged outcome shows we spoke with the lead
 * (attended, partially attended, or rescheduled, which takes a conversation to arrange). Notes, tasks,
 * unconfirmed / no-show / cancelled meetings, status edits and system events never count.
 *
 * Email comes from the Email module's own projection (mail linked to the lead or one of its deals, with the
 * sending or receiving mailbox's direction), not from crm_events: sending mail writes no CRM event, and
 * recording one would also end the first-contact SLA clocks and fire automations. Only the time and direction
 * are read, never a subject or body, and only mail already out of review counts. Needs the Email module for
 * the viewer (crm.email + pilot allowlist); without it email is simply not counted.
 *
 * Two clocks, because direction matters:
 *  - "out": the last time someone on our side reached out (a call placed, an email or WhatsApp message sent,
 *    a meeting held or rescheduled);
 *  - "in": the last time the lead reached us (an inbound call, email or WhatsApp message).
 * A lead is "waiting on us" when its last contact from them is newer than our last outreach.
 *
 * Events on the lead and on its deals both count (a call logged against a deal is still a call to the person), for
 * everyone who can see the lead: only the time, direction and channel are shown.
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
     * @return array<int, array{at: ?string, age_days: ?int, channel: ?string, direction: ?string, last_out_at: ?string, last_in_at: ?string, waiting_on_us: bool, tries_since: int, rhythm: array<int, int>, rhythm_from: string}>
     *                                                                                                                                                                         keyed by lead id; every id asked for is present
     */
    public function forLeads(array $leadIds, int $days = self::LIST_DAYS, ?CarbonImmutable $now = null, ?array $dealToLead = null): array
    {
        $leadIds = array_values(array_unique(array_map('intval', $leadIds)));
        $now ??= CarbonImmutable::now();
        $out = [];
        foreach ($leadIds as $id) {
            $out[$id] = $this->empty($days, $now);
        }
        if ($leadIds === []) {
            return $out;
        }

        // model id => lead id, for the lead itself and for each of its deals.
        $dealToLead ??= $this->dealsOf($leadIds);

        $since = $now->startOfDay()->subDays($days - 1);
        $meetings = $this->meetings($leadIds, $dealToLead, $now);
        $rows = $this->rows(Lead::class, $leadIds, $since)
            ->merge($dealToLead === [] ? [] : $this->rows(Deal::class, array_keys($dealToLead), $since))
            ->merge($meetings->filter(fn ($m) => strtotime($m['occurred_at']) >= $since->getTimestamp())->values());

        $lastOut = $this->latest(Lead::class, $leadIds, 'out', $dealToLead);
        $lastIn = $this->latest(Lead::class, $leadIds, 'in', $dealToLead);

        // Mail from the Email module: its window rows join the rhythm, its newest times join both clocks.
        $mail = $this->mail($leadIds, $dealToLead, $since, $now);
        $rows = $rows->merge($mail['rows']);
        foreach ($mail['in'] as $leadId => $at) {
            if (! isset($lastIn[$leadId]) || strtotime($at) > strtotime($lastIn[$leadId])) {
                $lastIn[$leadId] = $at;
            }
        }

        // A meeting or an email newer than every call / WhatsApp outreach is the last contact; remember which
        // channel that is for each lead, so it reads right even when it falls outside the rhythm window.
        $sourceChannel = [];
        foreach ($meetings as $meeting) {
            $leadId = (int) $meeting['model_id'];
            if (! isset($lastOut[$leadId]) || strtotime($meeting['occurred_at']) > strtotime($lastOut[$leadId])) {
                $lastOut[$leadId] = $meeting['occurred_at'];
                $sourceChannel[$leadId] = ['at' => $meeting['occurred_at'], 'channel' => 'meeting'];
            }
        }
        foreach ($mail['out'] as $leadId => $at) {
            if (! isset($lastOut[$leadId]) || strtotime($at) > strtotime($lastOut[$leadId])) {
                $lastOut[$leadId] = $at;
                $sourceChannel[$leadId] = ['at' => $at, 'channel' => 'email'];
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

        foreach ($sourceChannel as $leadId => $source) {
            if (isset($out[$leadId]) && $out[$leadId]['channel'] === null) {
                $out[$leadId]['channel'] = $source['channel'];
                $out[$leadId]['direction'] = 'outbound';
            }
        }

        return $out;
    }

    /**
     * What happened on one day (app-timezone calendar date), oldest first: each call, WhatsApp message, email
     * and meeting that counts as contact, with its channel, which side it came from and its outcome. Same
     * sources and same viewer-independent visibility as the rhythm cells, so a cell and its list always agree.
     *
     * @return list<array{at: string, channel: string, side: string, kind: string}>
     */
    public function dayEvents(int $leadId, string $date, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $tz = config('app.timezone');
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if ($day === false || $day->isFuture()) {
            return [];
        }
        $dayEnd = $day->endOfDay();

        $dealToLead = $this->dealsOf([$leadId]);
        $since = $day->startOfDay();

        $rows = $this->rows(Lead::class, [$leadId], $since)
            ->merge($dealToLead === [] ? [] : $this->rows(Deal::class, array_keys($dealToLead), $since))
            ->merge($this->meetings([$leadId], $dealToLead, $now))
            ->merge($this->mail([$leadId], $dealToLead, $since, $now)['rows']);

        return $rows
            ->filter(function (array $e) use ($since, $dayEnd) {
                $at = CarbonImmutable::parse($e['occurred_at']);

                return $at->greaterThanOrEqualTo($since) && $at->lessThanOrEqualTo($dayEnd);
            })
            ->sortBy(fn (array $e) => strtotime($e['occurred_at']))
            ->map(fn (array $e) => [
                'at' => $e['occurred_at'],
                'channel' => $e['channel'],
                'side' => $e['side'],
                'kind' => $e['slug'],
            ])
            ->values()
            ->all();
    }

    public static function enabled(): bool
    {
        return \App\Support\FeatureFlags::enabled(self::FLAG);
    }

    /** One lead, for the lead page: a 30-day rhythm and the last outreach with its channel and direction. */
    public function forLead(int $leadId, int $days = self::PAGE_DAYS, ?CarbonImmutable $now = null): array
    {
        $dealToLead = $this->dealsOf([$leadId]);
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
     * deal id => lead id for these leads' deals. Contact is shown to anyone who can see the lead, whatever
     * their access to the deals: a call, email or meeting on a deal is still contact with the person, and
     * only its time, direction and channel leave this service (never a note, subject or body).
     *
     * @param  array<int, int>  $leadIds
     * @return array<int, int>
     */
    private function dealsOf(array $leadIds): array
    {
        if ($leadIds === []) {
            return [];
        }

        return Deal::query()->whereIn('lead_id', $leadIds)->pluck('lead_id', 'id')
            ->map(fn ($id) => (int) $id)->all();
    }

    private function empty(int $days, ?CarbonImmutable $now = null): array
    {
        return [
            'at' => null, 'age_days' => null, 'channel' => null, 'direction' => null,
            'last_out_at' => null, 'last_in_at' => null,
            'waiting_on_us' => false, 'tries_since' => 0,
            'rhythm' => array_fill(0, $days, 0),
            // Calendar date (app timezone) of the first rhythm cell, so a day can be asked for by date.
            'rhythm_from' => ($now ?? CarbonImmutable::now())->setTimezone(config('app.timezone'))->startOfDay()->subDays($days - 1)->toDateString(),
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

    /**
     * Mail on these leads (or their visible deals) from the Email module, as window rows for the rhythm plus
     * the newest time per lead on each side over all time. One join over record links, messages and mailbox
     * copies; only time and direction leave the database. Copies still in review (or dismissed) are not
     * projected onto the record, so they do not count either.
     *
     * @param  array<int, int>  $leadIds
     * @param  array<int, int>  $dealToLead
     * @return array{rows: \Illuminate\Support\Collection<int, array<string, mixed>>, out: array<int, string>, in: array<int, string>}
     */
    private function mail(array $leadIds, array $dealToLead, CarbonImmutable $since, CarbonImmutable $now): array
    {
        $none = ['rows' => collect(), 'out' => [], 'in' => []];
        $user = user();
        if ($user === null || $user->company_id === null || ! EmailFeature::enabledFor($user)) {
            return $none;
        }

        $dealIds = array_keys($dealToLead);
        $base = fn () => DB::table('email_record_links as l')
            ->join('email_messages as m', 'm.conversation_id', '=', 'l.conversation_id')
            ->join('email_mailbox_copies as c', 'c.message_id', '=', 'm.id')
            ->where('l.company_id', $user->company_id)
            ->where('m.company_id', $user->company_id)
            ->where('c.company_id', $user->company_id)
            ->where('c.review_status', ReviewStatus::None->value)
            ->whereNotNull('m.sent_at')
            ->where('m.sent_at', '<=', $now)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('l.linkable_type', 'lead')->whereIn('l.linkable_id', $leadIds))
                ->when($dealIds !== [], fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where('l.linkable_type', 'deal')->whereIn('l.linkable_id', $dealIds))));

        $toLead = fn (string $type, int $id): ?int => $type === 'lead' ? $id : ($dealToLead[$id] ?? null);
        $side = fn (string $direction): string => $direction === 'inbound' ? 'in' : 'out';
        $tz = config('app.timezone');

        $result = $none;
        $base()
            ->groupBy('l.linkable_type', 'l.linkable_id', 'c.direction')
            ->select('l.linkable_type', 'l.linkable_id', 'c.direction', DB::raw('MAX(m.sent_at) as last_at'))
            ->get()
            ->each(function ($row) use ($toLead, $side, $tz, &$result) {
                $leadId = $toLead((string) $row->linkable_type, (int) $row->linkable_id);
                if ($leadId === null) {
                    return;
                }
                $key = $side((string) $row->direction);
                $at = CarbonImmutable::parse($row->last_at, $tz)->toIso8601String();
                if (! isset($result[$key][$leadId]) || strtotime($at) > strtotime($result[$key][$leadId])) {
                    $result[$key][$leadId] = $at;
                }
            });

        $result['rows'] = $base()
            ->where('m.sent_at', '>=', $since)
            ->select('m.id as message_id', 'l.linkable_type', 'l.linkable_id', 'c.direction', 'm.sent_at')
            ->get()
            ->map(function ($row) use ($toLead, $side, $tz) {
                $leadId = $toLead((string) $row->linkable_type, (int) $row->linkable_id);
                if ($leadId === null) {
                    return null;
                }
                $which = $side((string) $row->direction);

                return [
                    'model_type' => Lead::class,
                    'model_id' => $leadId,
                    'side' => $which,
                    'slug' => $which === 'in' ? 'email_received' : 'email_sent',
                    'channel' => 'email',
                    'occurred_at' => CarbonImmutable::parse($row->sent_at, $tz)->toIso8601String(),
                    'message_id' => (int) $row->message_id,
                ];
            })
            ->filter()
            // The join fans out: a conversation linked to the lead and to its deal, or a message with several
            // copies in one direction, comes back once per link and copy. One email is one row.
            ->unique(fn (array $row) => $row['model_id'].'|'.$row['message_id'].'|'.$row['side'])
            ->values();

        return $result;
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
