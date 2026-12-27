<?php

namespace App\Services\Wrapped;

use App\Models\DealFollowUp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the CRM knows of each client's own year, for the customer Wrapped
 * stories: ids, counts and dates only. The back office adds the rest and
 * decides who gets a story at all.
 */
class ClientWrappedTotalsService extends CompanyWrappedTotalsService
{
    /** Before the first record, for "since we first met". */
    private const THE_BEGINNING = '2000-01-01 00:00:00';

    /**
     * Clients who met us, spoke to us or flew over in the period, and everyone who ever
     * bought: the back office must know them even when only a webinar brings them up.
     *
     * @return array{year: int, timezone: string, through: string, callsComplete: bool, clients: list<array<string, mixed>>}
     */
    public function forClients(int $companyId, int $year, string $through): array
    {
        [$timezone, $from, $to] = $this->period($companyId, $year, $through);
        $day = fn (?string $moment): ?string => $moment !== null ? CarbonImmutable::parse($moment, 'UTC')->setTimezone($timezone)->toDateString() : null;

        $meetings = $this->meetingsByLead($companyId, $from, $to);
        $calls = $this->callsByLead($companyId, $from, $to);
        $purchases = $this->purchasesByLead($companyId, $from, $to);
        $trips = $this->tripsByLead($companyId, $from, $to, $timezone);

        $leadIds = collect([$meetings, $calls['rows'], $purchases['now'], $purchases['otherwise'], $trips])->flatMap(fn (Collection $rows) => $rows->keys())->unique()->sort()->values();
        // Merged and deleted clients are out.
        $leadIds = $leadIds->chunk(1000)->flatMap(fn (Collection $ids) => DB::table('leads')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->pluck('id'));

        $beginning = CarbonImmutable::parse(self::THE_BEGINNING, 'UTC');
        $firstMeetings = $this->meetingsByLead($companyId, $beginning, $to);
        $everyCall = $this->callsByLead($companyId, $beginning, $to);
        // Once older calls are archived, the first one on record may not be the first.
        $firstCalls = $everyCall['complete'] ? $everyCall['rows'] : collect();

        return [
            'year' => $year,
            'timezone' => $timezone,
            'through' => $through,
            'callsComplete' => $calls['complete'],
            'clients' => $leadIds->map(fn (int $id) => [
                'leadId' => $id,
                'meetings' => (int) ($meetings->get($id)->total ?? 0),
                'meetingMinutes' => (int) ($meetings->get($id)->minutes ?? 0),
                'calls' => (int) ($calls['rows']->get($id)->total ?? 0),
                'callMinutes' => intdiv((int) ($calls['rows']->get($id)->seconds ?? 0), 60),
                'firstMetOn' => $day($firstMeetings->get($id)->first_at ?? null),
                'firstCalledOn' => $day($firstCalls->get($id)->first_at ?? null),
                'homes' => (int) ($purchases['now']->get($id)->homes ?? 0),
                'boughtOn' => $day($purchases['now']->get($id)->bought_at ?? null),
                // Bought at a time this story cannot tell: an earlier year, a sale without a date, or after the
                // last day counted. That last one must not get the story of someone who has yet to buy.
                'boughtOtherwise' => $purchases['otherwise']->has($id),
                'trip' => $trips->get($id),
            ])->values()->all(),
        ];
    }

    /** @return Collection<int, \stdClass> total, minutes and first_at by lead */
    private function meetingsByLead(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->heldMeetings($companyId, $from, $to)
            ->leftJoin('deals', 'deals.id', '=', 'lead_follow_up.deal_id')
            ->whereRaw('COALESCE(deals.lead_id, lead_follow_up.lead_id) IS NOT NULL')
            ->selectRaw('COALESCE(deals.lead_id, lead_follow_up.lead_id) as client_id')
            ->selectRaw('COUNT(*) as total, MIN(lead_follow_up.next_follow_up_date) as first_at')
            ->selectRaw('SUM(COALESCE(lead_follow_up.duration, '.DealFollowUp::DEFAULT_DURATION_MINUTES.')) as minutes')
            ->groupBy('client_id')
            ->get()
            ->keyBy('client_id');
    }

    /**
     * Answered calls by the client they were with, one per call however many
     * phones rang. A call hangs on the client or on one of their deals.
     *
     * @return array{rows: Collection<int, \stdClass>, complete: bool}
     */
    private function callsByLead(int $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $endedId = $this->callKey->callTypes($companyId)->get('call_ended');

        if ($endedId === null) {
            return ['rows' => collect(), 'complete' => false];
        }

        $perCall = $this->endedCalls('crm_events', $companyId, (int) $endedId, $from, $to)
            ->leftJoin('deals', fn ($join) => $join->on('deals.id', '=', 'crm_events.model_id')->whereIn('crm_events.model_type', ['App\Models\Deal', 'deal']))
            ->where(fn (Builder $q) => $q->whereNotNull('deals.lead_id')->orWhereIn('crm_events.model_type', ['App\Models\Lead', 'lead']));
        $duration = $perCall->getGrammar()->wrap('crm_events.metadata->duration');
        $int = DB::connection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'SIGNED';
        $perCall
            ->selectRaw('COALESCE(deals.lead_id, crm_events.model_id) as client_id, '.self::ONE_CALL.", MIN(occurred_at) as started_at, MAX(CAST({$duration} AS {$int})) as seconds")
            ->groupBy('client_id', 'call_key', 'unkeyed_id');

        return [
            'rows' => DB::query()
                ->fromSub($perCall, 'calls')
                ->selectRaw('client_id, COUNT(*) as total, SUM(COALESCE(seconds, 0)) as seconds, MIN(started_at) as first_at')
                ->groupBy('client_id')
                ->get()
                ->keyBy('client_id'),
            'complete' => ! $this->endedCalls('crm_events_archive', $companyId, (int) $endedId, $from, $to)->exists(),
        ];
    }

    /**
     * Homes bought in the period, and who else is a buyer. Only a saved win
     * date counts here: telling a client the wrong day is worse than no story.
     *
     * @return array{now: Collection<int, \stdClass>, otherwise: Collection<int, int>}
     */
    private function purchasesByLead(int $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $won = $this->homesOn(DB::table('deals')
            ->where('deals.company_id', $companyId)
            ->where('deals.outcome_status', 'won')
            ->whereNotNull('deals.lead_id'))
            ->addSelect('deals.lead_id', 'deals.won_at')
            ->get();

        [$now, $otherwise] = $won->partition(fn ($home) => $home->won_at !== null && $from->lessThanOrEqualTo($home->won_at) && $to->greaterThan($home->won_at));

        return [
            'now' => $now->groupBy('lead_id')->map(fn (Collection $homes) => (object) ['homes' => $homes->count(), 'bought_at' => $homes->min('won_at')]),
            'otherwise' => $otherwise->countBy('lead_id'),
        ];
    }

    /**
     * The first trip that really happened: a flight marked as arrived, and the
     * next one marked as departed. Flight times are saved as local time.
     *
     * @return Collection<int, array{arrivedOn: string, leftOn: string|null}>
     */
    private function tripsByLead(int $companyId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): Collection
    {
        return DB::table('lead_flight_itineraries')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')
                ->from('leads')
                ->whereColumn('leads.id', 'lead_flight_itineraries.lead_id')
                ->where('leads.company_id', $companyId))
            ->whereNotNull('flight_date')
            ->where('flight_date', '>=', $from->setTimezone($timezone)->toDateTimeString())
            ->where('flight_date', '<', $to->setTimezone($timezone)->toDateTimeString())
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $in) => $in->where('direction', 'arrival')->where('status', 'arrived'))
                ->orWhere(fn (Builder $out) => $out->where('direction', 'departure')->where('status', 'departed')))
            ->orderBy('flight_date')
            ->get(['lead_id', 'direction', 'flight_date'])
            ->groupBy('lead_id')
            ->map(function (Collection $flights) {
                $arrival = $flights->firstWhere('direction', 'arrival');
                $departure = $arrival ? $flights->first(fn ($flight) => $flight->direction === 'departure' && $flight->flight_date > $arrival->flight_date) : null;

                return $arrival ? [
                    'arrivedOn' => substr($arrival->flight_date, 0, 10),
                    'leftOn' => $departure ? substr($departure->flight_date, 0, 10) : null,
                ] : null;
            })
            ->filter();
    }
}
