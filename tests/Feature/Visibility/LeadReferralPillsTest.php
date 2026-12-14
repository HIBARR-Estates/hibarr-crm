<?php

namespace Tests\Feature\Visibility;

use App\Http\Controllers\LeadContactController;
use App\Models\Lead;
use App\Models\User;
use App\Services\LeadContactSlaService;
use App\Services\LeadService;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * Referred leads on the Leads list, through the real service and controller code:
 * - the My leads / Referred by me / As relationship manager / Team pills
 *   (LeadService::applyRecordScope);
 * - the row label and view-only row menu (LeadService::attachVisibleVia);
 * - the contact-clock batch endpoint (LeadContactController::contactSlas).
 *
 * Fixture, viewer = user 7 (lead agent 40), teammate = user 5:
 *   1  owned by the viewer
 *   2  owned by the teammate, referred by the viewer
 *   3  owned by the teammate, the viewer is its relationship manager
 *   4  owned by the teammate
 *   5  owned by an outsider (99), referred by the viewer
 *   6  owned by an outsider
 *   7  no owner, referred by the viewer
 */
class LeadReferralPillsTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        session(['user_roles' => ['employee']]);

        foreach ([
            'crm.agent-teams', 'crm.lead-relationship-managers', 'crm.record-scope-pills',
            'crm.record-access-ui', 'crm.lead-referrer-access', LeadContactSlaService::FLAG,
        ] as $flag) {
            $this->setFeatureFlag($flag, true);
        }

        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 7]);
        $this->seedTeam(leadUserId: 5, memberUserIds: [7]);

        $this->insertLead(1, owner: 7);
        $this->insertLead(2, owner: 5, referredBy: 40);
        $this->insertLead(3, owner: 5);
        $this->insertLead(4, owner: 5);
        $this->insertLead(5, owner: 99, referredBy: 40);
        $this->insertLead(6, owner: 99);
        $this->insertLead(7, owner: null, referredBy: 40);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1, 'company_id' => 1, 'lead_id' => 3, 'user_id' => 7,
            'source' => 'manual', 'can_see_commission' => 1,
        ]);

        $this->app->forgetInstance(RecordVisibility::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    // ── Pills ────────────────────────────────────────────────────────────

    public function test_each_pill_lists_its_own_leads(): void
    {
        $this->actAs('owned');

        // Referred leads (2, 5, 7) and the RM lead (3) are listed only under their own pills.
        $this->assertEqualsCanonicalizing([1], $this->pillIds('mine'));
        $this->assertEqualsCanonicalizing([2, 5, 7], $this->pillIds('referred'));
        $this->assertEqualsCanonicalizing([3], $this->pillIds('managed'));
        // Team never repeats the viewer's own: not the RM lead (3), not the referred one (2).
        $this->assertEqualsCanonicalizing([4], $this->pillIds('team'));
    }

    public function test_pills_keep_earlier_filters(): void
    {
        $this->actAs('owned');
        DB::table('leads')->where('id', 5)->update(['company_id' => 2]);

        // A where before the pill must still hold for the referred rows (no escaping OR).
        $this->assertEqualsCanonicalizing([1], $this->pillIds('mine', fn ($q) => $q->where('leads.company_id', 1)));
        $this->assertEqualsCanonicalizing([2, 7], $this->pillIds('referred', fn ($q) => $q->where('leads.company_id', 1)));
    }

    public function test_a_lead_the_viewer_owns_and_referred_stays_in_my_leads(): void
    {
        $this->actAs('owned');
        DB::table('leads')->where('id', 1)->update(['referred_by_agent_id' => 40]);

        $this->assertContains(1, $this->pillIds('mine'));
        $this->assertContains(1, $this->pillIds('referred'));
    }

    public function test_a_lead_the_viewer_owns_and_manages_stays_in_my_leads(): void
    {
        $this->actAs('owned');
        DB::table('lead_relationship_managers')->insert(['id' => 2, 'company_id' => 1, 'lead_id' => 1, 'user_id' => 7, 'source' => 'manual']);

        $this->assertContains(1, $this->pillIds('mine'));
        $this->assertContains(1, $this->pillIds('managed'));
    }

    public function test_the_referred_pill_does_not_filter_when_the_flag_is_off(): void
    {
        $this->setFeatureFlag('crm.lead-referrer-access', false);
        $this->app->forgetInstance(RecordVisibility::class);
        $this->actAs('owned');

        $this->assertEqualsCanonicalizing([1], $this->pillIds('mine'));
        // The referred pill is no longer offered, so the request is not filtered by it.
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5, 6, 7], $this->pillIds('referred'));
    }

    // ── Row label and row menu ───────────────────────────────────────────

    public function test_rows_say_why_they_are_visible(): void
    {
        $this->actAs('owned');

        $via = $this->visibleVia([1, 2, 3, 5, 7]);

        $this->assertNull($via[1]['via']);              // mine
        $this->assertSame('team', $via[2]['via']);      // teammate-owned wins over referral
        $this->assertSame('rm', $via[3]['via']);
        $this->assertSame('referral', $via[5]['via']);
        $this->assertSame('referral', $via[7]['via']);  // ownerless referred lead
        // Referral rows are view only.
        $this->assertSame(['can_edit' => false, 'can_delete' => false], $via[5]['access']);
        $this->assertSame(['can_edit' => false, 'can_delete' => false], $via[7]['access']);
    }

    public function test_referral_label_does_not_need_the_record_access_flag(): void
    {
        $this->setFeatureFlag('crm.record-access-ui', false);
        $this->app->forgetInstance(RecordVisibility::class);
        $this->actAs('owned');

        $via = $this->visibleVia([2, 3, 5]);

        // Team / RM labels follow crm.record-access-ui; the referral label does not.
        $this->assertSame('referral', $via[2]['via']);
        $this->assertNull($via[3]['via']);
        $this->assertSame('referral', $via[5]['via']);
        $this->assertSame(['can_edit' => false, 'can_delete' => false], $via[5]['access']);
    }

    public function test_no_labels_for_a_role_that_lists_every_lead(): void
    {
        $this->actAs('all');

        $via = $this->visibleVia([2, 5]);

        $this->assertNull($via[2]['via']);
        $this->assertNull($via[5]['via']);
    }

    public function test_a_referred_lead_the_viewer_only_added_is_labelled_under_an_owned_scope(): void
    {
        $this->actAs('owned');
        // Lead 5 is owned by 99; the viewer added it but their scope lists only owned leads.
        DB::table('leads')->where('id', 5)->update(['added_by' => 7]);

        $via = $this->visibleVia([5]);

        $this->assertSame('referral', $via[5]['via']);
        $this->assertSame(['can_edit' => false, 'can_delete' => false], $via[5]['access']);
    }

    public function test_an_added_scope_viewer_gets_only_the_referral_label(): void
    {
        $this->actAs('added');
        // Lead 2 is a teammate's lead the viewer referred; lead 3 is one they manage as RM.
        DB::table('leads')->where('id', 3)->update(['referred_by_agent_id' => 40]);

        $via = $this->visibleVia([2, 3]);

        $this->assertSame('referral', $via[2]['via']);
        $this->assertSame('referral', $via[3]['via']);
    }

    // ── Contact-clock batch endpoint ─────────────────────────────────────

    public function test_endpoint_answers_only_the_leads_the_viewer_may_list(): void
    {
        $this->actAs('owned');
        $asked = $this->fakeSlaService();

        $data = $this->callEndpoint([1, 2, 3, 4, 5, 6, 7]);

        // owned scope: own (1), teammates' (2, 3, 4 — team level view), RM (3), referred (2, 5, 7).
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5, 7], array_map('intval', array_keys($data)));
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5, 7], $asked->ids);
    }

    public function test_endpoint_with_added_scope_answers_added_and_referred_only(): void
    {
        $this->actAs('added');
        DB::table('leads')->where('id', 4)->update(['added_by' => 7]);
        $this->fakeSlaService();

        $data = $this->callEndpoint([1, 2, 3, 4, 5, 6, 7]);

        // Lead 1 was added by the viewer too (the fixture's added_by is the owner).
        $this->assertEqualsCanonicalizing([1, 2, 4, 5, 7], array_map('intval', array_keys($data)));
    }

    public function test_endpoint_refuses_a_viewer_with_no_lead_access(): void
    {
        $this->actAs('none');
        $this->fakeSlaService();

        $this->expectException(HttpException::class);
        $this->callEndpoint([1]);
    }

    public function test_endpoint_refuses_a_viewer_with_no_lead_permission_row(): void
    {
        $this->actAs('');
        $this->fakeSlaService();

        $this->expectException(HttpException::class);
        $this->callEndpoint([1]);
    }

    public function test_endpoint_takes_at_most_200_ids(): void
    {
        $this->actAs('all');
        $rows = [];
        for ($id = 100; $id < 400; $id++) {
            $rows[] = ['id' => $id, 'company_id' => 1, 'lead_owner' => 7, 'added_by' => 7, 'client_name' => "Lead {$id}"];
        }
        DB::table('leads')->insert($rows);
        $asked = $this->fakeSlaService();

        $this->callEndpoint(range(100, 399));

        $this->assertCount(200, $asked->ids);
    }

    public function test_endpoint_answers_nothing_while_the_contact_clock_is_off(): void
    {
        $this->setFeatureFlag(LeadContactSlaService::FLAG, false);
        $this->actAs('all');
        $asked = $this->fakeSlaService();

        $this->assertSame([], $this->callEndpoint([1, 2]));
        $this->assertSame([], $asked->ids);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function actAs(string $viewScope): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = 7;
        $user->setRelation('roles', collect());
        $user->shouldReceive('permission')->andReturnUsing(
            fn (string $permission) => str_starts_with($permission, 'view_') ? $viewScope : 'none'
        );
        session(['user' => $user]);

        return $user;
    }

    /** @return list<int> */
    private function pillIds(string $pill, ?callable $before = null): array
    {
        $query = Lead::query();
        if ($before) {
            $before($query);
        }
        $method = new ReflectionMethod(LeadService::class, 'applyRecordScope');
        $method->setAccessible(true);
        $method->invoke(app(LeadService::class), $query, Request::create('/', 'GET', ['record_scope' => $pill]));

        return $query->pluck('leads.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{via: ?string, access: mixed}>
     */
    private function visibleVia(array $ids): array
    {
        $leads = new EloquentCollection(Lead::query()->whereIn('id', $ids)->get()->all());
        $method = new ReflectionMethod(LeadService::class, 'attachVisibleVia');
        $method->setAccessible(true);
        $method->invoke(app(LeadService::class), $leads);

        return $leads->mapWithKeys(fn (Lead $lead) => [
            (int) $lead->id => ['via' => $lead->visible_via, 'access' => $lead->row_access],
        ])->all();
    }

    /** Stands in for the clock service; records the lead ids it was asked for. */
    private function fakeSlaService(): object
    {
        $asked = new class
        {
            /** @var list<int> */
            public array $ids = [];
        };

        $this->mock(LeadContactSlaService::class, function ($mock) use ($asked) {
            $mock->shouldReceive('safely')->andReturnUsing(fn (callable $callback) => $callback());
            $mock->shouldReceive('currentForMany')->andReturnUsing(function (array $ids) use ($asked) {
                $asked->ids = array_map('intval', $ids);

                return collect($ids)->mapWithKeys(fn ($id) => [(int) $id => ['lead_id' => (int) $id]])->all();
            });
        });

        return $asked;
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function callEndpoint(array $ids): array
    {
        $response = app(LeadContactController::class)
            ->contactSlas(Request::create('/', 'GET', ['ids' => $ids]));

        return (array) ($response->getData(true)['data'] ?? []);
    }

    private function insertLead(int $id, ?int $owner, ?int $referredBy = null): void
    {
        DB::table('leads')->insert([
            'id' => $id,
            'company_id' => 1,
            'lead_owner' => $owner,
            'added_by' => $owner ?? 99,
            'client_name' => "Lead {$id}",
            'referred_by_agent_id' => $referredBy,
        ]);
    }

    /** @param  array<string, string>  $levels */
    private function seedTeam(int $leadUserId, array $memberUserIds, array $levels = ['leads_level' => 'view']): void
    {
        DB::table('agent_teams')->insert(array_merge([
            'id' => 1, 'company_id' => 1, 'name' => 'Team 1',
            'leads_level' => 'hidden', 'deals_level' => 'hidden', 'tasks_level' => 'hidden',
            'calls_level' => 'hidden', 'meetings_level' => 'hidden',
        ], $levels));

        foreach (array_unique(array_merge([$leadUserId], $memberUserIds)) as $userId) {
            DB::table('users')->insert(['id' => $userId, 'company_id' => 1, 'name' => "User {$userId}", 'status' => 'active']);
            DB::table('agent_team_members')->insert([
                'company_id' => 1, 'team_id' => 1, 'user_id' => $userId,
                'role' => $userId === $leadUserId ? 'lead' : 'member',
            ]);
        }
    }
}
