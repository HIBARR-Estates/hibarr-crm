<?php

namespace Tests\Feature\FinancialAssessment;

use App\Events\FinancialAssessmentFinalised;
use App\Events\FinancialAssessmentVerified;
use App\Listeners\FinancialAssessmentTimelineListener;
use App\Models\FinancialAssessment;
use App\Models\Lead;
use App\Models\LeadFinancialSummary;
use App\Services\CrmEventService;
use App\Services\FinancialAssessment\AssessmentService;
use App\Services\FinancialAssessment\FinancialAssessmentMerger;
use App\Services\FinancialAssessment\FinancialAssessmentRetention;
use App\Services\FinancialAssessment\LeadFinancialAccess;
use App\Services\FinancialAssessment\LeadFinancialFilters;
use App\Services\FinancialAssessment\LeadFinancialPermissionBackfill;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\Concerns\SetsFeatureFlags;
use Tests\FinancialAssessmentTestCase;

/** Phase 6: permissions, lead merge, erasure with the lead, timeline events, AI-summary guard. */
class LeadFinancialGovernanceTest extends FinancialAssessmentTestCase
{
    use SetsFeatureFlags;

    private AssessmentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->setFeatureFlag('crm.lead-financial-assessments', true);
        $this->service = app(AssessmentService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    private function finalise(Lead $lead, array $lines, bool $verify = false): FinancialAssessment
    {
        $draft = $this->service->startDraft($lead, $this->userId);
        $carried = $draft->lines()->get()->keyBy(fn ($line) => $line->type->key);
        foreach ($lines as $type => $amount) {
            $attrs = is_array($amount) ? $amount : ['amount' => $amount];
            isset($carried[$type]) ? $this->service->updateLine($carried[$type], $attrs) : $this->service->addLine($draft, $type, $attrs);
        }
        $final = $this->service->finalise($draft, $this->userId);

        return $verify ? $this->service->verify($final, $this->userId) : $final;
    }

    // ------------------------------------------------------------ permissions

    public function test_each_financial_permission_is_separate_and_sits_on_top_of_the_lead_permission(): void
    {
        $lead = $this->makeLead();
        $user = $this->signIn();
        $this->grantAll(['view_lead', 'edit_lead']);

        $this->assertSame(['view' => false, 'edit' => false, 'finalise' => false], LeadFinancialAccess::forLead($user, $lead));

        $this->grant('view_lead_financials');
        $this->assertSame(['view' => true, 'edit' => false, 'finalise' => false], LeadFinancialAccess::forLead($user, $lead));

        $this->grant('edit_lead_financials');
        $this->assertSame(['view' => true, 'edit' => true, 'finalise' => false], LeadFinancialAccess::forLead($user, $lead));

        $this->grant('finalise_lead_financials');
        $this->assertSame(['view' => true, 'edit' => true, 'finalise' => true], LeadFinancialAccess::forLead($user, $lead));
    }

    public function test_editing_and_finalising_need_view_as_well(): void
    {
        $lead = $this->makeLead();
        $user = $this->signIn();
        $this->grantAll(['view_lead', 'edit_lead', 'edit_lead_financials', 'finalise_lead_financials']);

        // Nobody changes what they cannot see.
        $this->assertSame(['view' => false, 'edit' => false, 'finalise' => false], LeadFinancialAccess::forLead($user, $lead));
    }

    public function test_the_lead_permission_still_decides_which_leads(): void
    {
        $mine = $this->makeLead('Mine');
        $theirs = $this->makeLead('Theirs');
        DB::table('leads')->where('id', $mine->id)->update(['lead_owner' => $this->userId]);
        DB::table('leads')->where('id', $theirs->id)->update(['lead_owner' => 99]);
        $user = $this->signIn();
        $this->grant('view_lead', 'owned');
        $this->grant('edit_lead', 'owned');
        $this->grantAll(['view_lead_financials', 'edit_lead_financials', 'finalise_lead_financials']);

        $this->assertSame(['view' => true, 'edit' => true, 'finalise' => true], LeadFinancialAccess::forLead($user, $mine->fresh()));
        $this->assertSame(['view' => false, 'edit' => false, 'finalise' => false], LeadFinancialAccess::forLead($user, $theirs->fresh()));
    }

    public function test_nothing_is_allowed_while_the_feature_is_off_or_nobody_is_signed_in(): void
    {
        $lead = $this->makeLead();
        $user = $this->signIn();
        $this->grantAll(['view_lead', 'edit_lead', 'view_lead_financials', 'edit_lead_financials', 'finalise_lead_financials']);
        $this->assertTrue(LeadFinancialAccess::canViewAny($user));

        $this->setFeatureFlag('crm.lead-financial-assessments', false);
        $this->assertFalse(LeadFinancialAccess::canViewAny($user));
        $this->assertSame(['view' => false, 'edit' => false, 'finalise' => false], LeadFinancialAccess::forLead($user, $lead));

        $this->setFeatureFlag('crm.lead-financial-assessments', true);
        Auth::forgetUser();
        $this->assertFalse(LeadFinancialAccess::canViewAny());
    }

    public function test_without_the_view_permission_the_filters_and_sort_do_nothing(): void
    {
        $this->signIn();
        $assessed = $this->makeLead('Assessed');
        $this->finalise($assessed, ['bank' => 1000.0]);
        $this->makeLead('Never');

        $names = function (array $params): array {
            $query = Lead::withoutGlobalScopes();
            app(LeadFinancialFilters::class)->apply($query, Request::create('/', 'GET', $params));

            return $query->pluck('client_name')->sort()->values()->all();
        };

        // No permission: asking for "assessed only" must not reveal who has been assessed.
        $this->assertSame(['Assessed', 'Never'], $names(['fa_has' => 'any']));
        $this->assertFalse(LeadFinancialFilters::enabled());

        $this->grant('view_lead_financials');
        $this->assertSame(['Assessed'], $names(['fa_has' => 'any']));
        $this->assertTrue(LeadFinancialFilters::enabled());
    }

    public function test_the_permissions_are_defined_for_new_companies_and_a_migration_adds_them(): void
    {
        // Module is not loadable without the full app, so read its definition as text.
        $module = file_get_contents(dirname(__DIR__, 3).'/app/Models/Module.php');
        $migration = file_get_contents(dirname(__DIR__, 3).'/database/migrations/2026_12_02_100000_add_lead_financial_permissions.php');

        foreach ([LeadFinancialAccess::VIEW, LeadFinancialAccess::EDIT, LeadFinancialAccess::FINALISE] as $permission) {
            $this->assertStringContainsString("'name' => '{$permission}'", $module);
            $this->assertStringContainsString("'{$permission}'", $migration);
        }
        // All-or-none, so a role either has the door or does not.
        $this->assertSame(3, preg_match_all("/ALL_NONE,\s+'display_name' => '[^']*Lead Financials',/", $module));
    }

    public function test_the_backfill_carries_lead_access_over_to_roles_and_users(): void
    {
        foreach (['view_lead', 'edit_lead', 'view_lead_financials', 'edit_lead_financials', 'finalise_lead_financials'] as $name) {
            DB::table('permissions')->insert(['name' => $name]);
        }
        $id = fn (string $name) => (int) DB::table('permissions')->where('name', $name)->value('id');
        $type = ['added' => 1, 'owned' => 2, 'both' => 3, 'all' => 4, 'none' => 5];

        // Roles: 10 views and edits (narrowed scopes still count), 11 only views, 12 has leads switched off.
        DB::statement('CREATE TABLE IF NOT EXISTS permission_role (permission_id INTEGER, role_id INTEGER, permission_type_id INTEGER DEFAULT 5)');
        foreach ([[10, 'view_lead', 'owned'], [10, 'edit_lead', 'added'], [11, 'view_lead', 'all'], [11, 'edit_lead', 'none'], [12, 'view_lead', 'none'], [12, 'edit_lead', 'none']] as [$role, $perm, $level]) {
            DB::table('permission_role')->insert(['permission_id' => $id($perm), 'role_id' => $role, 'permission_type_id' => $type[$level]]);
        }
        // Users: 5 views and edits, 6 only views. User 1 already had an explicit "none" for finalise.
        foreach ([[5, 'view_lead', 'all'], [5, 'edit_lead', 'all'], [6, 'view_lead', 'both'], [6, 'edit_lead', 'none']] as [$user, $perm, $level]) {
            DB::table('user_permissions')->insert(['user_id' => $user, 'permission_id' => $id($perm), 'permission_type_id' => $type[$level]]);
        }
        DB::table('user_permissions')->insert(['user_id' => 5, 'permission_id' => $id('finalise_lead_financials'), 'permission_type_id' => $type['none']]);

        $granted = app(LeadFinancialPermissionBackfill::class)->run();

        $roleHas = fn (int $role, string $perm) => DB::table('permission_role')->where('role_id', $role)->where('permission_id', $id($perm))->value('permission_type_id');
        $userHas = fn (int $user, string $perm) => DB::table('user_permissions')->where('user_id', $user)->where('permission_id', $id($perm))->value('permission_type_id');

        // View follows view_lead; edit and finalise follow edit_lead; always all-or-none (4).
        $this->assertSame([4, 4, 4], [$roleHas(10, 'view_lead_financials'), $roleHas(10, 'edit_lead_financials'), $roleHas(10, 'finalise_lead_financials')]);
        $this->assertSame([4, null, null], [$roleHas(11, 'view_lead_financials'), $roleHas(11, 'edit_lead_financials'), $roleHas(11, 'finalise_lead_financials')]);
        $this->assertSame([null, null, null], [$roleHas(12, 'view_lead_financials'), $roleHas(12, 'edit_lead_financials'), $roleHas(12, 'finalise_lead_financials')]);
        $this->assertSame([4, 4], [$userHas(5, 'view_lead_financials'), $userHas(5, 'edit_lead_financials')]);
        $this->assertSame([4, null, null], [$userHas(6, 'view_lead_financials'), $userHas(6, 'edit_lead_financials'), $userHas(6, 'finalise_lead_financials')]);
        // An explicit choice already on file is left alone.
        $this->assertSame(5, $userHas(5, 'finalise_lead_financials'));
        $this->assertSame(['roles' => 4, 'users' => 3], $granted);

        // Running it again changes nothing.
        $this->assertSame(['roles' => 0, 'users' => 0], app(LeadFinancialPermissionBackfill::class)->run());
    }

    // ------------------------------------------------------------ merge

    private function merge(Lead $primary, Lead $duplicate): array
    {
        return DB::transaction(fn () => app(FinancialAssessmentMerger::class)->merge($primary, $duplicate));
    }

    public function test_when_both_leads_have_a_current_final_the_survivors_stays_current(): void
    {
        $primary = $this->makeLead('Primary');
        $duplicate = $this->makeLead('Duplicate');
        $keptFinal = $this->finalise($primary, ['bank' => 10000.0]);
        $dupFinal = $this->finalise($duplicate, ['bank' => 99000.0], verify: true);

        $counts = $this->merge($primary, $duplicate);

        $this->assertSame(['moved' => 1, 'superseded' => 1, 'discarded_drafts' => 0], $counts);
        $this->assertSame('final', $keptFinal->fresh()->status->value);
        $this->assertSame($primary->id, $keptFinal->fresh()->current_lead_id);
        $moved = DB::table('financial_assessments')->find($dupFinal->id);
        $this->assertSame('superseded', $moved->status);
        $this->assertSame($primary->id, (int) $moved->lead_id);
        $this->assertNull($moved->current_lead_id);
        $this->assertNotNull($moved->verified_at, 'verification travels with the assessment');
        // The summary still describes the survivor's own assessment, and the duplicate's is gone.
        $this->assertEquals(10000, LeadFinancialSummary::withoutGlobalScopes()->find($primary->id)->available_now);
        $this->assertNull(LeadFinancialSummary::withoutGlobalScopes()->find($duplicate->id));
        $this->assertSame(2, DB::table('financial_assessments')->where('lead_id', $primary->id)->count());
    }

    public function test_a_duplicate_with_the_only_assessment_hands_it_to_the_survivor(): void
    {
        $primary = $this->makeLead('Primary');
        $duplicate = $this->makeLead('Duplicate');
        $final = $this->finalise($duplicate, ['bank' => 42000.0, 'salary' => 6000.0]);

        $counts = $this->merge($primary, $duplicate);

        $this->assertSame(['moved' => 1, 'superseded' => 0, 'discarded_drafts' => 0], $counts);
        $row = DB::table('financial_assessments')->find($final->id);
        $this->assertSame('final', $row->status);
        $this->assertSame($primary->id, (int) $row->current_lead_id);
        $summary = LeadFinancialSummary::withoutGlobalScopes()->find($primary->id);
        $this->assertEquals(42000, $summary->available_now);
        $this->assertEquals(6000, $summary->income_monthly);
        $this->assertSame($final->id, (int) $summary->current_assessment_id);
        $this->assertNull(LeadFinancialSummary::withoutGlobalScopes()->find($duplicate->id));
    }

    public function test_only_one_open_draft_survives_a_merge(): void
    {
        $primary = $this->makeLead('Primary');
        $duplicate = $this->makeLead('Duplicate');
        $keptDraft = $this->service->startDraft($primary, $this->userId);
        $dupDraft = $this->service->startDraft($duplicate, $this->userId);

        $both = $this->merge($primary, $duplicate);
        $this->assertSame(1, $both['discarded_drafts']);
        $this->assertNull(DB::table('financial_assessments')->find($keptDraft->id)->deleted_at);
        $this->assertNotNull(DB::table('financial_assessments')->find($dupDraft->id)->deleted_at);
        $this->assertSame($keptDraft->id, $this->service->openDraft($primary->fresh())->id);

        // A draft only the duplicate had is kept for the survivor.
        $other = $this->makeLead('Other');
        $loneDraft = $this->service->startDraft($other, $this->userId);
        $survivor = $this->makeLead('Survivor');
        $this->assertSame(0, $this->merge($survivor, $other)['discarded_drafts']);
        $this->assertSame($loneDraft->id, $this->service->openDraft($survivor->fresh())->id);
    }

    public function test_history_and_contributors_follow_the_survivor(): void
    {
        $primary = $this->makeLead('Primary');
        $duplicate = $this->makeLead('Duplicate');
        $this->finalise($duplicate, ['salary' => 5000.0]);
        Carbon::setTestNow('2026-12-12 10:00:00');
        $second = $this->finalise($duplicate, ['salary' => 5500.0]);
        $partner = $this->makeLead('Partner');
        $line = DB::table('financial_assessment_lines')->where('assessment_id', $second->id)->first();
        DB::table('financial_assessment_lines')->where('id', $line->id)->update(['contributor_lead_id' => $duplicate->id]);

        $counts = $this->merge($primary, $duplicate);

        $this->assertSame(2, $counts['moved']);
        $this->assertSame(1, DB::table('financial_assessments')->where('lead_id', $primary->id)->where('status', 'final')->count());
        $this->assertSame(1, DB::table('financial_assessments')->where('lead_id', $primary->id)->where('status', 'superseded')->count());
        $this->assertSame($primary->id, (int) DB::table('financial_assessment_lines')->find($line->id)->contributor_lead_id);
        $this->assertSame(0, DB::table('financial_assessments')->where('lead_id', $duplicate->id)->count());
        $this->assertNotNull($partner);
    }

    public function test_merging_leads_without_assessments_does_nothing(): void
    {
        $this->assertSame(
            ['moved' => 0, 'superseded' => 0, 'discarded_drafts' => 0],
            $this->merge($this->makeLead('A'), $this->makeLead('B')),
        );
    }

    // ------------------------------------------------------------ erasure

    public function test_erasing_a_lead_removes_every_assessment_line_and_summary_including_discarded_drafts(): void
    {
        $gone = $this->makeLead('Gone');
        $stays = $this->makeLead('Stays');
        $this->finalise($gone, ['bank' => 1000.0]);
        $this->finalise($gone, ['bank' => 2000.0]);
        $draft = $this->service->startDraft($gone, $this->userId);
        $this->service->discardDraft($draft); // soft-deleted, but still personal data
        $this->finalise($stays, ['bank' => 5000.0]);

        $erased = app(FinancialAssessmentRetention::class)->purgeForLead($gone->id);

        $this->assertSame(3, $erased);
        $this->assertSame(0, DB::table('financial_assessments')->where('lead_id', $gone->id)->count());
        $this->assertSame(0, DB::table('lead_financial_summaries')->where('lead_id', $gone->id)->count());
        $this->assertSame(1, DB::table('financial_assessments')->where('lead_id', $stays->id)->count());
        $this->assertSame(1, DB::table('financial_assessment_lines')->count(), 'only the other lead keeps lines');
        $this->assertSame(0, app(FinancialAssessmentRetention::class)->purgeForLead($gone->id));
    }

    public function test_the_lead_observer_erases_financials_but_not_during_a_merge(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3).'/app/Observers/LeadObserver.php');

        // The hook sits next to the merge guard, so a merge (which moves the data) never purges it.
        $this->assertMatchesRegularExpression(
            '/LeadMergeContext::involves\(\$leadContact->id\)\)\s*\{\s*app\(FinancialAssessmentRetention::class\)->purgeForLead/s',
            $source,
        );
    }

    // ------------------------------------------------------------ AI summaries

    public function test_the_lead_ai_summary_input_never_reads_financial_data(): void
    {
        $root = dirname(__DIR__, 3).'/app/Services/EntitySummary';

        foreach (glob($root.'/*.php') as $file) {
            $this->assertStringNotContainsStringIgnoringCase(
                'financial',
                file_get_contents($file),
                basename($file).' must not read financial assessments; adding them would be an explicit, reviewed opt-in.',
            );
        }
    }

    // ------------------------------------------------------------ timeline

    public function test_finalising_verifying_and_overriding_land_on_the_timeline_without_figures(): void
    {
        $recorded = [];
        $service = Mockery::mock(CrmEventService::class);
        $service->shouldReceive('record')->andReturnUsing(function (array $params) use (&$recorded) {
            $recorded[] = $params;

            return null;
        });
        $this->app->instance(CrmEventService::class, $service);
        Event::listen(FinancialAssessmentFinalised::class, [FinancialAssessmentTimelineListener::class, 'handleFinalised']);
        Event::listen(FinancialAssessmentVerified::class, [FinancialAssessmentTimelineListener::class, 'handleVerified']);

        $lead = $this->makeLead();
        $draft = $this->service->startDraft($lead, $this->userId);
        $this->service->addLine($draft, 'bank', ['amount' => 123456.0]);
        $final = $this->service->finalise($draft, $this->userId, ['available_now_override' => 98765, 'override_reason' => 'Savings confirmed by statement for 98765']);
        $this->service->verify($final, $this->userId);

        $this->assertSame(
            ['financial_assessment_finalised', 'financial_assessment_override', 'financial_assessment_verified'],
            array_column($recorded, 'event_type_slug'),
        );
        foreach ($recorded as $params) {
            $this->assertSame($lead->id, $params['model_id']);
            $this->assertSame($this->userId, $params['user_id']);
            $this->assertSame($final->id, $params['metadata']['assessment_id']);
            $this->assertSame('2026-11-12', $params['metadata']['as_of_date']);
            // The timeline is visible to people who may not see money.
            $encoded = json_encode($params);
            foreach (['123456', '98765', 'statement'] as $secret) {
                $this->assertStringNotContainsString($secret, $encoded);
            }
        }
    }

    public function test_a_plain_finalise_has_no_override_row_and_the_event_types_exist_in_config(): void
    {
        $recorded = [];
        $service = Mockery::mock(CrmEventService::class);
        $service->shouldReceive('record')->andReturnUsing(function (array $params) use (&$recorded) {
            $recorded[] = $params['event_type_slug'];

            return null;
        });
        $this->app->instance(CrmEventService::class, $service);
        Event::listen(FinancialAssessmentFinalised::class, [FinancialAssessmentTimelineListener::class, 'handleFinalised']);

        $this->finalise($this->makeLead(), ['bank' => 1.0]);

        $this->assertSame(['financial_assessment_finalised'], $recorded);

        $config = require dirname(__DIR__, 3).'/config/crm_events.php';
        $slugs = array_column($config['event_types'], 'slug');
        foreach (['financial_assessment_finalised', 'financial_assessment_verified', 'financial_assessment_override'] as $slug) {
            $this->assertContains($slug, $slugs);
        }
    }
}
