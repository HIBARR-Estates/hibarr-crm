<?php

namespace App\Services\Wrapped;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The counts behind the team stories of the end-of-year Wrapped: what each CRM
 * user did, and where the year's leads came from.
 *
 * People and leads are ids only. The back office matches them to its own
 * records and decides who may read what.
 */
class TeamWrappedTotalsService extends CompanyWrappedTotalsService
{
    /**
     * @return array{year: int, timezone: string, through: string, callsComplete: bool, people: list<array<string, mixed>>}
     */
    public function people(int $companyId, int $year, string $through): array
    {
        [$timezone, $from, $to] = $this->period($companyId, $year, $through);

        // The host held the meeting; older rows only know who added it.
        $meetings = $this->heldMeetings($companyId, $from, $to)
            ->whereRaw('COALESCE(lead_follow_up.host_id, lead_follow_up.added_by) IS NOT NULL')
            ->selectRaw('COALESCE(lead_follow_up.host_id, lead_follow_up.added_by) as user_id')
            ->selectRaw('SUBSTR(lead_follow_up.next_follow_up_date, 1, 13) as hour, COUNT(*) as total')
            ->groupBy('user_id', 'hour')
            ->get()
            ->groupBy('user_id');

        $calls = $this->callsByUser($companyId, $from, $to);
        $clients = $this->clientsByUser($companyId, $from, $to);
        $homes = $this->homesByUser($companyId, $from, $to);

        $userIds = collect([$meetings, $calls['rows'], $clients, $homes])->flatMap(fn (Collection $rows) => $rows->keys())->unique()->sort();

        return [
            'year' => $year,
            'timezone' => $timezone,
            'through' => $through,
            'callsComplete' => $calls['complete'],
            'people' => $userIds->map(function (int $userId) use ($meetings, $calls, $clients, $homes, $timezone) {
                $met = $meetings->get($userId, collect());
                $called = $calls['rows']->get($userId, collect());

                return [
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
                ];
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
