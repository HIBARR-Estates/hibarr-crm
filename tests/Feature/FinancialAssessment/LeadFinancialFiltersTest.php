<?php

namespace Tests\Feature\FinancialAssessment;

use App\Models\Lead;
use App\Services\FinancialAssessment\AssessmentService;
use App\Services\FinancialAssessment\LeadFinancialFilters;
use App\Services\LeadService;
use App\Support\LeadExportFields;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsFeatureFlags;
use Tests\FinancialAssessmentTestCase;

class LeadFinancialFiltersTest extends FinancialAssessmentTestCase
{
    use SetsFeatureFlags;

    private AssessmentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->setFeatureFlag('crm.lead-financial-assessments', true);
        $this->service = app(AssessmentService::class);
        // The filters, sort and export are for people who hold the view-financials permission.
        $this->grant('view_lead_financials');
        $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, array<string, mixed>|float>  $lines */
    private function assessed(string $name, array $lines, ?string $asOf = null, bool $verify = false): Lead
    {
        $lead = $this->makeLead($name);
        $this->finalise($lead, $lines, $asOf, $verify);

        return $lead;
    }

    private function finalise(Lead $lead, array $lines, ?string $asOf = null, bool $verify = false): void
    {
        $draft = $this->service->startDraft($lead, $this->userId, asOf: $asOf ? Carbon::parse($asOf) : null);
        $carried = $draft->lines()->get()->keyBy(fn ($line) => $line->type->key);
        foreach ($lines as $type => $spec) {
            $attrs = is_array($spec) ? $spec : ['amount' => $spec];
            isset($carried[$type]) ? $this->service->updateLine($carried[$type], $attrs) : $this->service->addLine($draft, $type, $attrs);
        }
        $final = $this->service->finalise($draft, $this->userId);
        if ($verify) {
            $this->service->verify($final, $this->userId);
        }
    }

    /** @return list<string> client names matching the filters, sorted */
    private function names(array $params): array
    {
        $query = Lead::withoutGlobalScopes();
        app(LeadFinancialFilters::class)->apply($query, Request::create('/', 'GET', $params));

        return $query->pluck('client_name')->sort()->values()->all();
    }

    public function test_has_any_none_stale_and_draft(): void
    {
        $this->assessed('Fresh', ['bank' => 1000.0]);
        $this->assessed('Old', ['bank' => 2000.0], '2026-06-01'); // due 2026-08-30
        $this->makeLead('Never');
        $drafting = $this->makeLead('Drafting');
        $this->service->addLine($this->service->startDraft($drafting, $this->userId), 'bank', ['amount' => 5]);

        $this->assertSame(['Fresh', 'Old'], $this->names(['fa_has' => 'any']));
        $this->assertSame(['Drafting', 'Never'], $this->names(['fa_has' => 'none']));
        $this->assertSame(['Old'], $this->names(['fa_has' => 'stale']));
        $this->assertSame(['Drafting'], $this->names(['fa_has' => 'draft']));
        $this->assertCount(4, $this->names(['fa_has' => 'nonsense']));
        $this->assertCount(4, $this->names([]));
    }

    public function test_a_draft_never_moves_a_figure_filter(): void
    {
        $lead = $this->assessed('Lead', ['bank' => 1000.0]);
        $draft = $this->service->startDraft($lead, $this->userId);
        $this->service->addLine($draft, 'bank', ['amount' => 99000.0]);

        $this->assertSame([], $this->names(['min_fa_available_now' => 50000]));
        $this->assertSame(['Lead'], $this->names(['max_fa_available_now' => 5000]));
    }

    public function test_verified_means_assessed_and_checked(): void
    {
        $this->assessed('Checked', ['bank' => 1.0], verify: true);
        $this->assessed('Unchecked', ['bank' => 1.0]);
        $this->makeLead('Never');

        $this->assertSame(['Checked'], $this->names(['fa_verified' => '1']));
        // "Not verified" is about assessed leads; a lead never assessed is not in either list.
        $this->assertSame(['Unchecked'], $this->names(['fa_verified' => '0']));
        $this->assertCount(3, $this->names(['fa_verified' => 'maybe']));
    }

    public function test_amount_ranges_are_inclusive_and_exclude_unassessed_leads(): void
    {
        $this->assessed('Low', ['bank' => 10000.0, 'salary' => 2000.0]);
        $this->assessed('Mid', ['bank' => 40000.0, 'salary' => 5000.0]);
        $this->assessed('High', ['bank' => 90000.0, 'salary' => 9000.0]);
        $this->makeLead('Never');

        $this->assertSame(['High', 'Mid'], $this->names(['min_fa_available_now' => 40000]));
        $this->assertSame(['Low', 'Mid'], $this->names(['max_fa_available_now' => 40000]));
        $this->assertSame(['Mid'], $this->names(['min_fa_available_now' => 20000, 'max_fa_available_now' => 50000]));
        $this->assertSame(['High'], $this->names(['min_fa_income_monthly' => 6000]));
        $this->assertSame(['High', 'Mid'], $this->names(['min_fa_disposable_monthly' => 5000]));
        // Several figures all apply to the same assessment.
        $this->assertSame(['Mid'], $this->names(['min_fa_available_now' => 20000, 'max_fa_income_monthly' => 6000]));
        // A bound that is not a number is ignored rather than matching nothing.
        $this->assertCount(4, $this->names(['min_fa_available_now' => 'lots']));
    }

    public function test_assessed_within_n_days(): void
    {
        $this->assessed('Today', ['bank' => 1.0]);
        $this->assessed('LastMonth', ['bank' => 1.0], '2026-10-12');
        $this->assessed('LastYear', ['bank' => 1.0], '2025-11-12');
        $this->makeLead('Never');

        $this->assertSame(['Today'], $this->names(['fa_age_days_max' => 7]));
        $this->assertSame(['LastMonth', 'Today'], $this->names(['fa_age_days_max' => 31]));
        $this->assertSame(['LastMonth', 'LastYear', 'Today'], $this->names(['fa_age_days_max' => 400]));
    }

    public function test_line_type_filters_look_at_the_current_final_only(): void
    {
        $this->assessed('HasCrypto', ['bank' => 1000.0, 'crypto' => ['amount' => 1.0, 'currency' => 'EUR']]);
        $this->assessed('BankOnly', ['bank' => 1000.0]);
        $this->makeLead('Never');
        // A line that existed in an earlier assessment no longer counts once removed from the current one.
        $moved = $this->assessed('WasCrypto', ['bank' => 1000.0, 'crypto' => ['amount' => 1.0, 'currency' => 'EUR']]);
        $draft = $this->service->startDraft($moved, $this->userId);
        $this->service->removeLine($draft->lines()->get()->first(fn ($l) => $l->type->key === 'crypto'));
        $this->service->finalise($draft, $this->userId);

        $this->assertSame(['HasCrypto'], $this->names(['fa_type' => ['crypto']]));
        $this->assertSame(['BankOnly', 'HasCrypto', 'WasCrypto'], $this->names(['fa_type' => 'bank,crypto']));
        // "Has no line of this type" keeps leads that were never assessed.
        $this->assertSame(['BankOnly', 'Never', 'WasCrypto'], $this->names(['fa_type' => ['crypto'], 'fa_type_mode' => 'not_in']));
        // A mode the filter does not offer is not a mode.
        $this->assertSame(['HasCrypto'], $this->names(['fa_type' => ['crypto'], 'fa_type_mode' => 'empty']));
    }

    public function test_type_and_certainty_describe_the_same_line(): void
    {
        $this->assessed('Match', ['bank' => ['amount' => 1000.0, 'certainty' => 'confirmed'], 'salary' => ['amount' => 100.0, 'certainty' => 'uncertain']]);
        $this->assessed('Split', ['bank' => ['amount' => 1000.0, 'certainty' => 'uncertain'], 'salary' => ['amount' => 100.0, 'certainty' => 'confirmed']]);

        $this->assertSame(['Match', 'Split'], $this->names(['fa_certainty' => ['confirmed']]));
        $this->assertSame(['Match'], $this->names(['fa_type' => ['bank'], 'fa_certainty' => ['confirmed']]));
        $this->assertSame(['Split'], $this->names(['fa_type' => ['salary'], 'fa_certainty' => ['confirmed']]));
        $this->assertCount(2, $this->names(['fa_certainty' => ['sure']]));
    }

    public function test_every_filter_is_ignored_while_the_feature_flag_is_off(): void
    {
        $this->assessed('A', ['bank' => 1.0]);
        $this->makeLead('B');
        $this->setFeatureFlag('crm.lead-financial-assessments', false);

        $this->assertSame(['A', 'B'], $this->names(['fa_has' => 'none', 'min_fa_available_now' => 99999, 'fa_type' => ['crypto']]));
    }

    public function test_sorting_by_available_now_puts_unassessed_leads_last_either_way(): void
    {
        $this->assessed('Mid', ['bank' => 5000.0]);
        $this->assessed('High', ['bank' => 9000.0]);
        $this->assessed('Low', ['bank' => 1000.0]);
        $this->makeLead('Never');

        foreach ([['asc', ['Low', 'Mid', 'High', 'Never']], ['desc', ['High', 'Mid', 'Low', 'Never']]] as [$direction, $expected]) {
            $query = Lead::withoutGlobalScopes()->select('leads.*');
            app(LeadFinancialFilters::class)->applySort($query, $direction);
            $this->assertSame($expected, $query->pluck('client_name')->all(), $direction);
        }
    }

    public function test_the_lead_service_knows_every_financial_key_and_cleans_saved_views(): void
    {
        foreach (LeadFinancialFilters::keys() as $key) {
            $this->assertContains($key, LeadService::FILTER_KEYS, $key);
        }
        $this->assertContains('fa_type', LeadService::MODE_FILTER_KEYS);
        $this->assertSame(['not_in'], LeadService::modesFor('fa_type'));

        $cleaned = LeadService::sanitizeFilterPayload([
            'fa_has' => 'stale',
            'fa_verified' => '1',
            'min_fa_available_now' => '25000',
            'fa_age_days_max' => '90',
            'fa_type' => ['crypto'],
            'fa_type_mode' => 'not_in',
            // Not a known key at all.
            'fa_has_extra' => 'x',
        ]);
        $this->assertSame(['fa_has', 'fa_verified', 'min_fa_available_now', 'fa_age_days_max', 'fa_type', 'fa_type_mode'], array_keys($cleaned));

        // Made-up word, non-number, negative age, unknown mode.
        $this->assertSame([], LeadService::sanitizeFilterPayload([
            'fa_has' => 'sometimes', 'fa_verified' => 'yes', 'max_fa_income_monthly' => 'lots',
            'fa_age_days_max' => '-5', 'fa_type_mode' => 'empty',
        ]));
    }

    public function test_the_modal_options_follow_the_companys_active_types(): void
    {
        DB::table('financial_assessment_line_types')->where('key', 'rent')->update(['is_active' => false]);

        $options = app(LeadFinancialFilters::class)->options($this->companyId);

        $this->assertContains('salary', array_column($options['types'], 'value'));
        $this->assertNotContains('rent', array_column($options['types'], 'value'));
        $this->assertSame(['confirmed', 'likely', 'uncertain'], array_column($options['certainties'], 'value'));
        $this->assertSame('EUR', $options['reporting_currency']);
    }

    public function test_export_offers_and_resolves_financial_columns_only_while_enabled(): void
    {
        $lead = $this->assessed('Exported', ['bank' => 42000.0, 'salary' => 6500.0], verify: true);
        $lead->load('financialSummary');

        $this->assertArrayHasKey('fa_available_now', LeadExportFields::definitions());
        $this->assertSame(['financialSummary'], LeadExportFields::relationsFor(['fa_available_now', 'client_name']));

        $this->assertSame(
            [42000.0, 6500.0, 6500.0, 'EUR', 'Yes', '2026-11-12', '2027-02-10'],
            LeadExportFields::mapLead($lead, ['fa_available_now', 'fa_income_monthly', 'fa_disposable_monthly', 'fa_currency', 'fa_verified', 'fa_as_of_date', 'fa_refresh_due_on']),
        );

        $never = $this->makeLead('Never')->load('financialSummary');
        $this->assertSame([null, null, null], LeadExportFields::mapLead($never, ['fa_available_now', 'fa_verified', 'fa_as_of_date']));

        $this->setFeatureFlag('crm.lead-financial-assessments', false);
        $this->assertSame([], LeadExportFields::filterRequested(['fa_available_now']));
    }
}
