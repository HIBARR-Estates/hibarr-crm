<?php

namespace App\Services\Wrapped;

use App\Models\LeadContactSla;
use App\Support\FeatureFlags;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The counts behind the team stories of the end-of-year Wrapped: what each CRM
 * user did, and where the year's leads came from.
 *
 * People and leads are ids only. The backend matches them to its own
 * records and decides who may read what.
 */
class TeamWrappedTotalsService extends CompanyWrappedTotalsService
{
    /**
     * @return array{year: int, timezone: string, through: string, callsComplete: bool, failedParts: list<array{part: string, code: string|null}>, people: list<array<string, mixed>>}
     */
    public function people(int $companyId, int $year, string $through): array
    {
        [$timezone, $from, $to] = $this->period($companyId, $year, $through);

        // The host held the meeting; older rows only know who added it.
        $meetings = $this->part('meetings', fn () => $this->heldMeetings($companyId, $from, $to)
            ->whereRaw('COALESCE(lead_follow_up.host_id, lead_follow_up.added_by) IS NOT NULL')
            ->selectRaw('COALESCE(lead_follow_up.host_id, lead_follow_up.added_by) as user_id')
            ->selectRaw('SUBSTR(lead_follow_up.next_follow_up_date, 1, 13) as hour, COUNT(*) as total')
            ->groupBy('user_id', 'hour')
            ->get()
            ->groupBy('user_id'));
        $calls = $this->part('calls', fn () => $this->callsByUser($companyId, $from, $to));
        $clients = $this->part('clients', fn () => $this->clientsByUser($companyId, $from, $to));
        $homes = $this->part('homes', fn () => $this->homesByUser($companyId, $from, $to));

        // A story can do without each of these, so one that fails is left out and named.
        $failed = [];
        $optional = function (string $field, Closure $count, mixed $without) use (&$failed) {
            try {
                return $count();
            } catch (Throwable $e) {
                report($e);
                $failed[$field] = ['part' => $field, 'code' => WrappedCountFailed::codeOf($e)];

                return $without;
            }
        };
        $roads = $optional('longestRoadDays', fn () => $this->longestRoadByUser($companyId, $from, $to), collect());
        $greetings = $optional('firstContacts', fn () => $this->firstContactsByUser($companyId, $from, $to, $timezone), ['rows' => collect(), 'since' => null]);
        $trips = $optional('tripsByMonth', fn () => $this->tripMonthsByUser($companyId, $from, $to, $timezone), collect());
        $notes = $optional('notes', fn () => $this->notesByUser($companyId, $from, $to), collect());
        $emails = $optional('emails', fn () => $this->emailsByUser($companyId, $from, $to), collect());
        $newFeatures = $optional('newFeatures', fn () => $this->newFeatures($from, $to), null);

        $userIds = collect([$meetings, $calls['rows'], $clients, $homes, $greetings['rows'], $trips, $notes, $emails])->flatMap(fn (Collection $rows) => $rows->keys())->unique()->sort();

        return [
            'year' => $year,
            'timezone' => $timezone,
            'through' => $through,
            'callsComplete' => $calls['complete'],
            // The first day anybody's first contact was timed.
            'firstContactsSince' => $greetings['since'],
            ...($newFeatures === null ? [] : ['newFeatures' => $newFeatures]),
            'failedParts' => array_values($failed),
            'people' => $userIds->map(function (int $userId) use ($meetings, $calls, $clients, $homes, $roads, $greetings, $trips, $notes, $emails, $timezone, $failed) {
                $met = $meetings->get($userId, collect());
                $called = $calls['rows']->get($userId, collect());
                $greeted = $greetings['rows']->get($userId);

                // A failed count is left out: a zero would be read as "none".
                return array_diff_key([
                    'userId' => $userId,
                    'meetingsByMonth' => $this->months($met, $timezone),
                    'callsByMonth' => $this->months($called, $timezone),
                    'meetingsByWeekday' => $this->weekdays($met, $timezone),
                    'callsByWeekday' => $this->weekdays($called, $timezone),
                    // Measured by the phone system, never assumed.
                    'callMinutes' => intdiv((int) $called->sum('seconds'), 60),
                    'longestCallMinutes' => intdiv((int) $called->max('longest'), 60),
                    'busiestDay' => $this->busiestDay($calls['complete'] ? $met->concat($called) : $met, $timezone),
                    'clients' => $clients->get($userId)['total'] ?? 0,
                    'countries' => $clients->get($userId)['countries'] ?? [],
                    'homes' => (int) $homes->get($userId, 0),
                    'longestRoadDays' => (int) $roads->get($userId, 0),
                    'firstContacts' => [
                        'total' => (int) ($greeted->total ?? 0),
                        'inTime' => (int) ($greeted->in_time ?? 0),
                        'fastestMinutes' => intdiv((int) ($greeted->fastest ?? 0), 60),
                    ],
                    'tripsByMonth' => $trips->get($userId, array_fill(0, 12, 0)),
                    'notes' => (int) $notes->get($userId, 0),
                    'emails' => (int) $emails->get($userId, 0),
                ], $failed);
            })->values()->all(),
        ];
    }

    /**
     * @return array{year: int, timezone: string, through: string, leads: list<array<string, mixed>>}
     */
    public function leadOrigins(int $companyId, int $year, string $through): array
    {
        [$timezone, $from, $to] = $this->period($companyId, $year, $through);

        $leads = DB::table('leads')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $from->toDateTimeString())
            ->where('created_at', '<', $to->toDateTimeString());

        $marketing = DB::table('lead_marketing')
            ->whereIn('lead_id', (clone $leads)->select('id'))
            ->orderByDesc('id') // keyBy keeps the last, so the oldest row wins.
            ->get(['lead_id', 'utm_source', 'utm_medium', 'utm_campaign', 'facebook_click_id', 'facebook_lead_id'])
            ->keyBy('lead_id');

        [$isoByName, $names] = $this->countryLookup();

        $met = $this->heldMeetings($companyId, $from, $to)
            ->leftJoin('deals', 'deals.id', '=', 'lead_follow_up.deal_id')
            ->selectRaw('COALESCE(deals.lead_id, lead_follow_up.lead_id) as client_id')
            ->distinct()
            ->pluck('client_id')
            ->flip();

        $bought = $this->homesOn($this->wonDeals($companyId, $from, $to))
            ->addSelect('deals.lead_id')
            ->get()
            ->countBy('lead_id');

        return [
            'year' => $year,
            'timezone' => $timezone,
            'through' => $through,
            'leads' => $leads->orderBy('id')->get(['id', 'source_id', 'country', 'created_at'])->map(function ($lead) use ($marketing, $met, $bought, $isoByName, $names) {
                $row = $marketing->get($lead->id);
                $iso = $isoByName[mb_strtolower(trim((string) $lead->country))] ?? null;

                return [
                    'leadId' => (int) $lead->id,
                    'createdAt' => CarbonImmutable::parse($lead->created_at, 'UTC')->toIso8601String(),
                    'sourceId' => $lead->source_id !== null ? (int) $lead->source_id : null,
                    'utmSource' => $row->utm_source ?? null,
                    'utmMedium' => $row->utm_medium ?? null,
                    'utmCampaign' => $row->utm_campaign ?? null,
                    'facebookForm' => ($row->facebook_lead_id ?? '') !== '',
                    'facebookClickedAt' => $this->clickedAt($row->facebook_click_id ?? null),
                    'country' => $iso !== null ? ['iso' => $iso, 'name' => $names[$iso] ?? $iso] : null,
                    'met' => $met->has($lead->id),
                    'homes' => (int) $bought->get($lead->id, 0),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Answered calls per user: the leg that ended is the one that was taken.
     *
     * @return array{rows: Collection<int, Collection<int, \stdClass>>, complete: bool}
     */
    private function callsByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $endedId = $this->callKey->callTypes($companyId)->get('call_ended');

        if ($endedId === null) {
            return ['rows' => collect(), 'complete' => false];
        }

        $perCall = $this->endedCalls('crm_events', $companyId, (int) $endedId, $from, $to)
            ->whereNotNull('user_id');
        $perCall
            ->selectRaw('user_id, '.self::ONE_CALL.', MIN(occurred_at) as ended_at, '.$this->callSeconds($perCall, 'metadata').' as seconds')
            ->groupBy('user_id', 'call_key', 'unkeyed_id');

        return [
            'rows' => DB::query()
                ->fromSub($perCall, 'calls')
                ->selectRaw('user_id, SUBSTR(ended_at, 1, 13) as hour, COUNT(*) as total, SUM(COALESCE(seconds, 0)) as seconds, MAX(seconds) as longest')
                ->groupBy('user_id', 'hour')
                ->get()
                ->groupBy('user_id'),
            'complete' => ! $this->endedCalls('crm_events_archive', $companyId, (int) $endedId, $from, $to)->exists(),
        ];
    }

    /** @return Collection<int, array{total: int, countries: list<array{iso: string, name: string, clients: int}>}> the people each user met */
    private function clientsByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        [$isoByName, $names] = $this->countryLookup();

        return $this->heldMeetings($companyId, $from, $to)
            ->leftJoin('deals', 'deals.id', '=', 'lead_follow_up.deal_id')
            ->join('leads', 'leads.id', '=', DB::raw('COALESCE(deals.lead_id, lead_follow_up.lead_id)'))
            ->whereRaw('COALESCE(lead_follow_up.host_id, lead_follow_up.added_by) IS NOT NULL')
            ->selectRaw('COALESCE(lead_follow_up.host_id, lead_follow_up.added_by) as user_id, leads.id as client_id, leads.country as country')
            ->distinct()
            ->get()
            ->groupBy('user_id')
            ->map(function (Collection $clients) use ($isoByName, $names) {
                $counts = $clients
                    ->map(fn ($client) => $isoByName[mb_strtolower(trim((string) $client->country))] ?? null)
                    ->filter()
                    ->countBy()
                    ->all();
                uksort($counts, fn (string $a, string $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);

                return [
                    'total' => $clients->count(),
                    'countries' => array_map(
                        fn (string $iso) => ['iso' => $iso, 'name' => $names[$iso] ?? $iso, 'clients' => $counts[$iso]],
                        array_keys($counts),
                    ),
                ];
            });
    }

    /** @return Collection<int, int> homes on the won deals each user looks after */
    private function homesByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->homesOn($this->wonDeals($companyId, $from, $to))
            ->join('lead_agents', 'lead_agents.id', '=', 'deals.agent_id')
            ->addSelect('lead_agents.user_id')
            ->get()
            ->whereNotNull('user_id')
            ->countBy('user_id');
    }

    /**
     * Days from a client's first day in our records to their purchase, the most
     * per user. Only a saved win date counts: an estimated one could be off by months.
     *
     * @return Collection<int, int>
     */
    private function longestRoadByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->homesOn($this->wonDeals($companyId, $from, $to))
            ->whereNotNull('deals.won_at')
            ->join('lead_agents', 'lead_agents.id', '=', 'deals.agent_id')
            ->join('leads', 'leads.id', '=', 'deals.lead_id')
            ->addSelect('lead_agents.user_id', 'deals.won_at', 'leads.created_at as known_since')
            ->get()
            ->whereNotNull('user_id')
            ->whereNotNull('known_since')
            ->groupBy('user_id')
            ->map(fn (Collection $homes) => max(0, (int) $homes->max(
                fn ($home) => (int) floor((strtotime($home->won_at) - strtotime($home->known_since)) / 86400),
            )));
    }

    /**
     * New leads each user was the first to contact, against the clock of the
     * lead's entry channel. A clock that never started timed nobody. A lead that
     * came in through several channels has several clocks: it counts once, and as
     * in time only if all of them were met. `fastest` is in working seconds;
     * below a minute it is more likely a click than a call.
     *
     * @return array{rows: Collection<int, \stdClass>, since: string|null}
     */
    private function firstContactsByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        $clocks = fn (): Builder => DB::table('lead_contact_slas')->where('company_id', $companyId)->whereNotNull('started_at');
        $since = $clocks()->min('started_at');

        $leads = $clocks()
            ->where('status', LeadContactSla::STATUS_MET)
            ->whereNotNull('contacted_by_user_id')
            ->where('contacted_at', '>=', $from->toDateTimeString())
            ->where('contacted_at', '<', $to->toDateTimeString())
            ->selectRaw('contacted_by_user_id as user_id, MIN(CASE WHEN met_in_time = 1 THEN 1 ELSE 0 END) as in_time')
            ->selectRaw('MIN(CASE WHEN elapsed_working_seconds >= 60 THEN elapsed_working_seconds END) as fastest')
            ->groupBy('contacted_by_user_id', 'lead_id');

        return [
            'rows' => DB::query()->fromSub($leads, 'contacted')
                ->selectRaw('user_id, COUNT(*) as total, SUM(in_time) as in_time, MIN(fastest) as fastest')
                ->groupBy('user_id')
                ->get()
                ->keyBy('user_id'),
            'since' => $since !== null ? CarbonImmutable::parse($since, 'UTC')->setTimezone($timezone)->toDateString() : null,
        ];
    }

    /**
     * Clients who really landed, once each, in the month of their first arrival.
     * They belong to the agent of the trip's deal, or else the client's owner.
     * Flight times are saved as local time.
     *
     * @return Collection<int, list<int>>
     */
    private function tripMonthsByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): Collection
    {
        return DB::table('lead_flight_itineraries')
            ->join('leads', 'leads.id', '=', 'lead_flight_itineraries.lead_id')
            ->leftJoin('deals', 'deals.id', '=', 'lead_flight_itineraries.deal_id')
            ->leftJoin('lead_agents', 'lead_agents.id', '=', 'deals.agent_id')
            ->where('leads.company_id', $companyId)
            ->whereNull('leads.deleted_at')
            ->where('direction', 'arrival')
            ->where('lead_flight_itineraries.status', 'arrived')
            ->where('flight_date', '>=', $from->setTimezone($timezone)->toDateTimeString())
            ->where('flight_date', '<', $to->setTimezone($timezone)->toDateTimeString())
            ->orderBy('flight_date')
            ->orderBy('lead_flight_itineraries.id')
            ->get(['leads.id as lead_id', DB::raw('COALESCE(lead_agents.user_id, leads.lead_owner) as user_id'), 'flight_date as landed_at'])
            // The first arrival only, before anybody is credited: a later trip may be somebody else's.
            ->unique('lead_id')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->map(function (Collection $clients) {
                $months = array_fill(0, 12, 0);
                foreach ($clients as $client) {
                    $months[(int) substr($client->landed_at, 5, 2) - 1]++;
                }

                return $months;
            });
    }

    /** @return Collection<int, int> notes each user wrote on leads and deals here, not those an integration brought in */
    private function notesByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $written = fn (string $notes, string $records, string $key): Collection => DB::table($notes)
            ->join($records, "{$records}.id", '=', "{$notes}.{$key}")
            ->where("{$records}.company_id", $companyId)
            ->whereNull("{$notes}.integration_origin")
            ->whereNotNull("{$notes}.added_by")
            ->where("{$notes}.created_at", '>=', $from->toDateTimeString())
            ->where("{$notes}.created_at", '<', $to->toDateTimeString())
            ->selectRaw("{$notes}.added_by as user_id, COUNT(*) as total")
            ->groupBy("{$notes}.added_by")
            ->get();

        return $this->totalsByUser($written('lead_notes', 'leads', 'lead_id')->concat($written('deal_notes', 'deals', 'deal_id')));
    }

    /** @return Collection<int, int> emails each user sent themselves; the archive keeps older ones */
    private function emailsByUser(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $types = DB::table('crm_event_types')->where('slug', 'email_sent')->pluck('id');

        // One transaction, so an email moved to the archive in between is not seen twice.
        return DB::transaction(fn () => $this->totalsByUser(collect(['crm_events', 'crm_events_archive'])->flatMap(fn (string $table) => DB::table($table)
            ->where('company_id', $companyId)
            ->whereIn('event_type_id', $types)
            ->where('generation_type', 'user_generated')
            ->whereNotNull('user_id')
            ->where('occurred_at', '>=', $from->toDateTimeString())
            ->where('occurred_at', '<', $to->toDateTimeString())
            ->selectRaw('user_id, COUNT(*) as total')
            ->groupBy('user_id')
            ->get())));
    }

    /**
     * @param  Collection<int, \stdClass>  $rows  `user_id`, `total`
     * @return Collection<int, int>
     */
    private function totalsByUser(Collection $rows): Collection
    {
        return $rows->groupBy('user_id')->map(fn (Collection $own) => (int) $own->sum('total'));
    }

    /** New features announced in What's New, without those still switched off or yet to come. */
    private function newFeatures(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return DB::table('feature_announcements')
            ->where('kind', 'new')
            ->where('published_at', '>=', $from->toDateTimeString())
            ->where('published_at', '<', $to->toDateTimeString())
            ->where('published_at', '<=', now()->toDateTimeString())
            ->pluck('feature_flag')
            ->filter(fn (?string $flag) => ! $flag || FeatureFlags::enabled($flag))
            ->count();
    }

    /**
     * Twelve counts, January first, in the company's time zone.
     *
     * @param  Collection<int, \stdClass>  $rows  `hour` as "Y-m-d H", `total`
     * @return list<int>
     */
    private function months(Collection $rows, string $timezone): array
    {
        $months = array_fill(0, 12, 0);

        foreach ($rows as $row) {
            $local = CarbonImmutable::createFromFormat('Y-m-d H', (string) $row->hour, 'UTC')->setTimezone($timezone);
            $months[$local->month - 1] += (int) $row->total;
        }

        return $months;
    }

    /**
     * The one day with the most in it, in the company's time zone. Null when
     * two days tie: neither of them was "the" busiest.
     *
     * @param  Collection<int, \stdClass>  $rows  `hour` as "Y-m-d H", `total`
     * @return array{date: string, count: int}|null
     */
    private function busiestDay(Collection $rows, string $timezone): ?array
    {
        $days = $rows
            ->groupBy(fn ($row) => CarbonImmutable::createFromFormat('Y-m-d H', (string) $row->hour, 'UTC')->setTimezone($timezone)->toDateString())
            ->map(fn (Collection $day) => (int) $day->sum('total'));
        $most = $days->filter(fn (int $count) => $count === $days->max());

        return $most->count() === 1 ? ['date' => (string) $most->keys()->first(), 'count' => $most->first()] : null;
    }

    /** The click time inside a Facebook click id ("fb.1.<milliseconds>.<id>"); a bare id has none. */
    private function clickedAt(?string $clickId): ?string
    {
        return preg_match('/^fb\.\d+\.(\d{13})\./', (string) $clickId, $part) === 1
            ? CarbonImmutable::createFromTimestampMsUTC((int) $part[1])->toIso8601String()
            : null;
    }
}
