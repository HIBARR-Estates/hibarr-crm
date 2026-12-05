<?php

namespace App\Services\FinancialAssessment;

use App\Enums\FinancialLineCertainty;
use App\Models\FinancialAssessmentLineType;
use App\Models\Lead;
use App\Scopes\CompanyScope;
use App\Support\ExclusionFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

/**
 * Leads-list filters over a lead's financial assessment. Figures are read from the
 * one-row `lead_financial_summaries` read model (current final assessment only, so a
 * draft never moves a filter); line filters look at the current final's lines.
 *
 * Every predicate is an EXISTS subquery, so it never multiplies rows, never clashes
 * with the list's own joins, and stays inside whatever leads the caller may already see.
 * All of it is ignored while the `crm.lead-financial-assessments` flag is off, and for
 * anyone without the `view_lead_financials` permission (no filtering by what they cannot see).
 *
 *   fa_has              any | none | stale | draft
 *   fa_verified         1 (verified) | 0 (assessed, not verified yet)
 *   min_/max_ fa_*      available_now, income_monthly, disposable_monthly (reporting currency)
 *   fa_age_days_max     assessed within the last N days
 *   fa_type[]           has a line of one of these types (fa_type_mode=not_in: has none)
 *   fa_certainty[]      has a line with one of these certainties
 *
 * When both a type and a certainty are picked they describe the *same* line
 * ("a confirmed crypto line"), not two unrelated lines.
 */
class LeadFinancialFilters
{
    public const FLAG = 'crm.lead-financial-assessments';

    public const HAS = ['any', 'none', 'stale', 'draft'];

    /** Range filter key => summary column. */
    public const RANGES = [
        'fa_available_now' => 'available_now',
        'fa_income_monthly' => 'income_monthly',
        'fa_disposable_monthly' => 'disposable_monthly',
    ];

    /** Sort key the list's `sort_by` accepts for "available now". */
    public const SORT_KEY = 'fa_available_now';

    /**
     * Every request param these filters read (the `fa_type_mode` companion is added by
     * LeadService from MODE_FILTER_KEYS).
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = ['fa_has', 'fa_verified', 'fa_age_days_max', 'fa_type', 'fa_certainty'];
        foreach (array_keys(self::RANGES) as $range) {
            $keys[] = 'min_'.$range;
            $keys[] = 'max_'.$range;
        }

        return $keys;
    }

    /**
     * Whether the signed-in person may use the financial filters, sort, column and export:
     * the feature is on and they hold the view-financials permission.
     */
    public static function enabled(): bool
    {
        return LeadFinancialAccess::canViewAny();
    }

    /** @param  Builder<Lead>  $query */
    public function apply(Builder $query, Request $request): void
    {
        if (! self::enabled()) {
            return;
        }

        $has = $request->get('fa_has');
        $has = is_string($has) && in_array($has, self::HAS, true) ? $has : null;

        if ($has === 'none') {
            $query->whereNotExists(fn (QueryBuilder $q) => $this->summary($q));
        } elseif ($has === 'draft') {
            $query->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('financial_assessments as fa_draft')
                ->whereColumn('fa_draft.lead_id', 'leads.id')
                ->where('fa_draft.status', 'draft')
                ->whereNull('fa_draft.deleted_at'));
        }

        // Everything that is a fact about the current final assessment shares one EXISTS.
        $predicates = $this->summaryPredicates($request, $has);
        if ($predicates !== []) {
            $query->whereExists(function (QueryBuilder $q) use ($predicates) {
                $this->summary($q);
                foreach ($predicates as [$column, $operator, $value]) {
                    $q->where('fs.'.$column, $operator, $value);
                }
            });
        }

        $this->applyLines($query, $request);
    }

    /** Order by the available-now figure; leads with no assessment sort last either way. */
    public function applySort(Builder $query, string $direction): void
    {
        $query->leftJoin('lead_financial_summaries as fs_sort', 'fs_sort.lead_id', '=', 'leads.id')
            ->orderByRaw('fs_sort.available_now is null')
            ->orderBy('fs_sort.available_now', $direction === 'desc' ? 'desc' : 'asc');
    }

    /**
     * What the filter modal offers for the line filters.
     *
     * @return array{types: list<array{value: string, label: string}>, certainties: list<array{value: string, label: string}>, reporting_currency: string}
     */
    public function options(int $companyId): array
    {
        $types = FinancialAssessmentLineType::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get(['key', 'label'])
            ->map(fn ($type) => ['value' => $type->key, 'label' => $type->label])->all();

        return [
            'types' => $types,
            'certainties' => array_map(
                fn (FinancialLineCertainty $case) => ['value' => $case->value, 'label' => ucfirst($case->value)],
                FinancialLineCertainty::cases(),
            ),
            'reporting_currency' => app(AssessmentService::class)->reportingCurrency($companyId),
        ];
    }

    /** @return list<array{0: string, 1: string, 2: mixed}> [column, operator, value] on the summary row */
    private function summaryPredicates(Request $request, ?string $has): array
    {
        $predicates = [];

        if ($has === 'stale') {
            $predicates[] = ['refresh_due_on', '<', now()->toDateString()];
        }

        $verified = $request->get('fa_verified');
        if (in_array((string) $verified, ['1', '0'], true)) {
            $predicates[] = ['verified', '=', (int) $verified];
        }

        foreach (self::RANGES as $key => $column) {
            foreach (['min_' => '>=', 'max_' => '<='] as $prefix => $operator) {
                $value = $request->get($prefix.$key);
                if (is_numeric($value)) {
                    $predicates[] = [$column, $operator, (float) $value];
                }
            }
        }

        $days = $request->get('fa_age_days_max');
        if (is_numeric($days) && (int) $days >= 0) {
            $predicates[] = ['as_of_date', '>=', now()->subDays((int) $days)->toDateString()];
        }

        // "any" asks for nothing beyond having a summary row.
        if ($has === 'any' && $predicates === []) {
            $predicates[] = ['lead_id', '>', 0];
        }

        return $predicates;
    }

    /** @param  Builder<Lead>  $query */
    private function applyLines(Builder $query, Request $request): void
    {
        $typeFilter = ExclusionFilter::resolve(
            ExclusionFilter::modeOf($request, 'fa_type', ['not_in']),
            $this->values($request->get('fa_type')),
        );
        $certainties = array_values(array_intersect(
            $this->values($request->get('fa_certainty')),
            array_map(fn (FinancialLineCertainty $case) => $case->value, FinancialLineCertainty::cases()),
        ));

        $typeKeys = $typeFilter === null ? [] : $typeFilter[1];

        if ($typeFilter !== null && $typeFilter[0] === 'not_in') {
            $query->whereNotExists(fn (QueryBuilder $q) => $this->lines($q, $typeKeys, []));
            $typeKeys = [];
        }

        if ($typeKeys !== [] || $certainties !== []) {
            $query->whereExists(fn (QueryBuilder $q) => $this->lines($q, $typeKeys, $certainties));
        }
    }

    /** The lead's summary row (one per lead, current final only). */
    private function summary(QueryBuilder $q): QueryBuilder
    {
        return $q->selectRaw('1')->from('lead_financial_summaries as fs')->whereColumn('fs.lead_id', 'leads.id');
    }

    /**
     * A line of the lead's current final assessment, optionally of given types and certainties.
     *
     * @param  list<string>  $typeKeys
     * @param  list<string>  $certainties
     */
    private function lines(QueryBuilder $q, array $typeKeys, array $certainties): QueryBuilder
    {
        $q->selectRaw('1')
            ->from('financial_assessments as fa')
            ->join('financial_assessment_lines as fl', 'fl.assessment_id', '=', 'fa.id')
            ->whereColumn('fa.current_lead_id', 'leads.id')
            ->whereNull('fa.deleted_at')
            ->whereNull('fl.deleted_at');

        if ($typeKeys !== []) {
            $q->join('financial_assessment_line_types as ft', 'ft.id', '=', 'fl.type_id')->whereIn('ft.key', $typeKeys);
        }
        if ($certainties !== []) {
            $q->whereIn('fl.certainty', $certainties);
        }

        return $q;
    }

    /** @return list<string> */
    private function values(mixed $value): array
    {
        $list = is_array($value) ? $value : (($value === null || $value === '') ? [] : explode(',', (string) $value));

        return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $list), fn ($v) => $v !== ''));
    }
}
