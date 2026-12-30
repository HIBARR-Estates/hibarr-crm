<?php

namespace App\Services\Wrapped;

use App\Services\CallLog\CallKey;
use App\Services\Dashboard\DashboardMetricsService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One company's year in counts, for the end-of-year Wrapped story.
 *
 * Runs behind an API token, where no user is signed in and CompanyScope does
 * nothing, so every query here names the company itself.
 *
 * The year and the weekdays follow the company's own time zone. The reader
 * names the last day to count, because a story can close before the year does.
 */
class CompanyWrappedTotalsService
{
    private const TOP_COUNTRIES = 5;

    /**
     * What makes one call, to group by as `call_key` and `unkeyed_id`. An event
     * whose key could not be saved (see CallKey::assignFor) counts as a call of
     * its own, so one failed write cannot lose it.
     */
    protected const ONE_CALL = 'call_key, CASE WHEN call_key IS NULL THEN crm_events.id END as unkeyed_id';

    /** Spellings found in free-text country fields that the countries table does not hold. */
    private const COUNTRY_ALIASES = [
        'deutschland' => 'DE',
        'österreich' => 'AT',
        'oesterreich' => 'AT',
        'schweiz' => 'CH',
        'türkiye' => 'TR',
        'turkiye' => 'TR',
        'türkei' => 'TR',
        'uk' => 'GB',
        'england' => 'GB',
        'great britain' => 'GB',
        'usa' => 'US',
        'niederlande' => 'NL',
        'zypern' => 'CY',
        'north cyprus' => 'CY',
        'northern cyprus' => 'CY',
    ];

    public function __construct(protected CallKey $callKey) {}

    /** @return array<string, mixed> */
    public function forYear(int $companyId, int $year, string $through): array
    {
        [$timezone, $from, $to] = $this->period($companyId, $year, $through);

        return [
            'year' => $year,
            'timezone' => $timezone,
            'through' => $through,
            // False until the last day is over: the numbers will move.
            'periodClosed' => now()->greaterThanOrEqualTo($to),
            'generatedAt' => now()->toIso8601String(),
            'countries' => $this->part('countries', fn () => $this->countries($companyId, $from, $to)),
            'deals' => $this->part('deals', fn () => $this->deals($companyId, $from, $to)),
            'meetings' => $this->part('meetings', fn () => $this->meetings($companyId, $from, $to, $timezone)),
            'calls' => $this->part('calls', fn () => $this->calls($companyId, $from, $to, $timezone)),
        ];
    }

    /**
     * Runs one count, so that a failure names it.
     *
     * @template T
     *
     * @param  Closure(): T  $count
     * @return T
     */
    protected function part(string $name, Closure $count): mixed
    {
        try {
            return $count();
        } catch (Throwable $e) {
            throw new WrappedCountFailed($name, $e);
        }
    }

    /** @return array{0: string, 1: CarbonImmutable, 2: CarbonImmutable} time zone, first moment, first moment after the last day */
    protected function period(int $companyId, int $year, string $through): array
    {
        $timezone = $this->timezone($companyId);

        return [
            $timezone,
            CarbonImmutable::create($year, 1, 1, 0, 0, 0, $timezone)->utc(),
            CarbonImmutable::parse($through, $timezone)->startOfDay()->addDay()->utc(),
        ];
    }

    protected function timezone(int $companyId): string
    {
        $timezone = (string) DB::table('companies')->where('id', $companyId)->value('timezone');

        return in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $timezone : 'UTC';
    }

    /**
     * Where the year's new leads live. The field is free text, so values are
     * matched to the countries table; what cannot be matched is reported, not
     * counted as another country.
     *
     * @return array{total: int, leadsWithCountry: int, unrecognised: int, top: list<array{iso: string, name: string, leads: int}>}
     */
    private function countries(int $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('leads')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $from->toDateTimeString())
            ->where('created_at', '<', $to->toDateTimeString())
            ->whereNotNull('country')
            ->where('country', '<>', '')
            ->groupBy('country')
            ->selectRaw('country, COUNT(*) as total')
            ->get();

        [$isoByName, $names] = $this->countryLookup();
        $counts = [];
        $unrecognised = 0;

        foreach ($rows as $row) {
            $key = mb_strtolower(trim((string) $row->country));
            $iso = $isoByName[$key] ?? null;

            if ($iso === null) {
                $unrecognised += (int) $row->total;

                continue;
            }

            $counts[$iso] = ($counts[$iso] ?? 0) + (int) $row->total;
        }

        // Most leads first; the code breaks ties so a rerun gives the same order.
        uksort($counts, fn (string $a, string $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);

        $top = [];
        foreach (array_slice($counts, 0, self::TOP_COUNTRIES, true) as $iso => $leads) {
            $top[] = ['iso' => $iso, 'name' => $names[$iso] ?? $iso, 'leads' => $leads];
        }

        return [
            'total' => count($counts),
            'leadsWithCountry' => array_sum($counts),
            'unrecognised' => $unrecognised,
            'top' => $top,
        ];
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} lower-case spelling => ISO code, ISO code => name */
    protected function countryLookup(): array
    {
        $isoByName = self::COUNTRY_ALIASES;
        $names = [];

        foreach (DB::table('countries')->get(['iso', 'iso3', 'name', 'nicename']) as $country) {
            $iso = strtoupper((string) $country->iso);
            $names[$iso] = (string) $country->nicename;

            foreach ([$country->iso, $country->iso3, $country->name, $country->nicename] as $spelling) {
                if ($spelling !== null && $spelling !== '') {
                    $isoByName[mb_strtolower((string) $spelling)] = $iso;
                }
            }
        }

        return [$isoByName, $names];
    }

    /**
     * Won deals and the homes on them, dated as the dashboard dates them:
     * won_at, or the last update where won_at was never stamped. `estimated`
     * says how many rest on that fallback.
     *
     * @return array{won: int, estimated: int, homes: int}
     */
    private function deals(int $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $won = fn (): Builder => $this->wonDeals($companyId, $from, $to);

        return [
            'won' => $won()->count(),
            'estimated' => $won()->whereNull('deals.won_at')->count(),
            'homes' => DB::query()->fromSub($this->homesOn($won()), 'homes')->count(),
        ];
    }

    protected function wonDeals(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('deals')
            ->where('deals.company_id', $companyId)
            ->where('deals.outcome_status', 'won')
            ->whereRaw('COALESCE(deals.won_at, deals.updated_at) >= ?', [$from->toDateTimeString()])
            ->whereRaw('COALESCE(deals.won_at, deals.updated_at) < ?', [$to->toDateTimeString()]);
    }

    /** One home per deal and product; package-only deals have none. */
    protected function homesOn(Builder $wonDeals): Builder
    {
        return $wonDeals
            ->join('lead_products', 'lead_products.deal_id', '=', 'deals.id')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')
                ->from('properties')
                ->whereColumn('properties.product_id', 'lead_products.product_id'))
            ->distinct()
            ->select('lead_products.deal_id', 'lead_products.product_id');
    }

    /**
     * A meeting without a saved length counts as held but adds no minutes:
     * a story tells what is on record, not what a meeting usually takes.
     *
     * @return array{held: int, minutes: int, byWeekday: list<int>}
     */
    private function meetings(int $companyId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        $rows = $this->heldMeetings($companyId, $from, $to)
            ->selectRaw('SUBSTR(lead_follow_up.next_follow_up_date, 1, 13) as hour')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(COALESCE(lead_follow_up.duration, 0)) as minutes')
            ->groupBy('hour')
            ->get();

        return [
            'held' => (int) $rows->sum('total'),
            'minutes' => (int) $rows->sum('minutes'),
            'byWeekday' => $this->weekdays($rows, $timezone),
        ];
    }

    protected function heldMeetings(int $companyId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DashboardMetricsService::heldMeetings()
            // The table has no company column: it belongs to its deal's or lead's company.
            ->where(fn ($q) => $q
                ->whereExists(fn (Builder $deal) => $deal->selectRaw('1')->from('deals')
                    ->whereColumn('deals.id', 'lead_follow_up.deal_id')
                    ->where('deals.company_id', $companyId))
                ->orWhere(fn ($lead) => $lead
                    ->whereNull('lead_follow_up.deal_id')
                    ->whereExists(fn (Builder $l) => $l->selectRaw('1')->from('leads')
                        ->whereColumn('leads.id', 'lead_follow_up.lead_id')
                        ->where('leads.company_id', $companyId))))
            ->where('lead_follow_up.next_follow_up_date', '>=', $from->toDateTimeString())
            ->where('lead_follow_up.next_follow_up_date', '<', $to->toDateTimeString())
            ->toBase();
    }

    /**
     * Answered calls, one per call however many phones rang.
     *
     * Old events may have been moved to the archive, which does not keep the
     * call a leg belongs to. `complete` is false when that happened to calls
     * of this year, so the reader can leave the number out.
     *
     * @return array{answered: int, minutes: int, complete: bool, firstRecordedAt: string|null, byWeekday: list<int>}
     */
    private function calls(int $companyId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        $endedId = $this->callKey->callTypes($companyId)->get('call_ended');

        if ($endedId === null) {
            return [
                'answered' => 0,
                'minutes' => 0,
                'complete' => false,
                'firstRecordedAt' => null,
                'byWeekday' => array_fill(0, 7, 0),
            ];
        }

        $perCall = $this->endedCalls('crm_events', $companyId, $endedId, $from, $to);
        $perCall
            ->selectRaw(self::ONE_CALL.', MIN(occurred_at) as ended_at, '.$this->callSeconds($perCall, 'metadata').' as seconds')
            ->groupBy('call_key', 'unkeyed_id');

        $rows = DB::query()
            ->fromSub($perCall, 'calls')
            ->selectRaw('SUBSTR(ended_at, 1, 13) as hour, COUNT(*) as total, SUM(COALESCE(seconds, 0)) as seconds, MIN(ended_at) as first_at')
            ->groupBy('hour')
            ->get();

        $first = $rows->min('first_at');

        return [
            'answered' => (int) $rows->sum('total'),
            'minutes' => intdiv((int) $rows->sum('seconds'), 60),
            'complete' => ! $this->endedCalls('crm_events_archive', $companyId, $endedId, $from, $to)->exists(),
            'firstRecordedAt' => $first !== null ? CarbonImmutable::parse($first, 'UTC')->toIso8601String() : null,
            'byWeekday' => $this->weekdays($rows, $timezone),
        ];
    }

    /** SQL for the length of one call: the longest of its legs, as the phone system measured it. */
    protected function callSeconds(Builder $query, string $column): string
    {
        $int = DB::connection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'SIGNED';

        return "MAX(CAST({$query->getGrammar()->wrap("{$column}->duration")} AS {$int}))";
    }

    protected function endedCalls(string $table, int $companyId, int $endedId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table($table)
            ->where("{$table}.company_id", $companyId)
            ->where("{$table}.event_type_id", $endedId)
            ->where("{$table}.occurred_at", '>=', $from->toDateTimeString())
            ->where("{$table}.occurred_at", '<', $to->toDateTimeString());
    }

    /**
     * Count per weekday, Monday first. Stored times are UTC, so each hour is
     * moved to the company's time zone (daylight saving included) first.
     *
     * @param  Collection<int, \stdClass>  $rows  `hour` as "Y-m-d H", `total`
     * @return list<int>
     */
    protected function weekdays(Collection $rows, string $timezone): array
    {
        $days = array_fill(0, 7, 0);

        foreach ($rows as $row) {
            $local = CarbonImmutable::createFromFormat('Y-m-d H', (string) $row->hour, 'UTC')->setTimezone($timezone);
            $days[$local->dayOfWeekIso - 1] += (int) $row->total;
        }

        return $days;
    }
}
