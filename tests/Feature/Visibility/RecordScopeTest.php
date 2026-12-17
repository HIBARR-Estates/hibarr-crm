<?php

namespace Tests\Feature\Visibility;

use App\Models\Deal;
use App\Models\User;
use App\Services\Visibility\DealAccess;
use App\Services\Visibility\Entity;
use App\Services\Visibility\RecordScope;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * The Mine / Team / All pills (crm.record-scope-pills): which pills a viewer gets, which one
 * a page opens on (asked for, else remembered, else Mine), that Team never repeats the
 * viewer's own records, and that nothing is active while the flag is off.
 */
class RecordScopeTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        session(['user_roles' => ['employee']]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_team_pill_needs_a_team_level_and_all_pill_needs_an_all_role(): void
    {
        $this->enable();

        // No team: only Mine, plus All for a role that lists everyone's leads.
        $this->assertSame(['mine'], RecordScope::options($this->user(7, 'owned'), Entity::Leads)['pills']);
        $this->assertSame(['mine', 'all'], RecordScope::options($this->user(7, 'all'), Entity::Leads)['pills']);

        $this->seedTeam(5, [7], ['leads_level' => 'view']);
        $options = RecordScope::options($this->user(7, 'owned'), Entity::Leads);
        $this->assertSame(['mine', 'team'], $options['pills']);
        $this->assertSame(['id' => 1, 'name' => 'Team 1'], $options['team']);
        $this->assertSame(['mine', 'team', 'all'], RecordScope::options($this->user(7, 'all'), Entity::Leads)['pills']);

        // A hidden level for that entity offers no Team pill.
        $this->assertSame(['mine'], RecordScope::options($this->user(7, 'owned'), Entity::Deals)['pills']);
    }

    public function test_leads_offer_referred_and_rm_pills_only_when_they_have_leads(): void
    {
        $this->enable();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        $this->app->forgetInstance(RecordVisibility::class);

        // A lead agent with no referred leads, and no RM links: no extra pills.
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 7]);
        $this->assertSame(['mine'], RecordScope::options($this->user(7, 'owned'), Entity::Leads)['pills']);

        DB::table('leads')->insert(['id' => 1, 'company_id' => 1, 'lead_owner' => 5, 'added_by' => 5, 'referred_by_agent_id' => 40]);
        DB::table('leads')->insert(['id' => 2, 'company_id' => 1, 'lead_owner' => 5, 'added_by' => 5]);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1, 'company_id' => 1, 'lead_id' => 2, 'user_id' => 7, 'source' => 'manual', 'can_see_commission' => 1,
        ]);
        $this->app->forgetInstance(RecordVisibility::class);

        $this->assertSame(['mine', 'referred', 'managed'], RecordScope::options($this->user(7, 'owned'), Entity::Leads)['pills']);
        $this->assertSame(['mine', 'referred', 'managed', 'all'], RecordScope::options($this->user(7, 'all'), Entity::Leads)['pills']);
        // An added role scope never lists RM leads, so it gets no RM pill.
        $this->assertSame(['mine', 'referred'], RecordScope::options($this->user(7, 'added'), Entity::Leads)['pills']);
        // Leads only.
        $this->assertSame(['mine'], RecordScope::options($this->user(7, 'owned'), Entity::Deals)['pills']);

        $this->setFeatureFlag('crm.lead-referrer-access', false);
        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        $this->app->forgetInstance(RecordVisibility::class);
        $this->assertSame(['mine'], RecordScope::options($this->user(7, 'owned'), Entity::Leads)['pills']);
    }

    public function test_page_opens_on_the_asked_then_remembered_then_mine(): void
    {
        $this->enable();
        $this->seedTeam(5, [7], ['leads_level' => 'view']);
        $viewer = $this->user(7, 'owned');

        $this->assertSame('mine', RecordScope::active(Request::create('/'), $viewer, Entity::Leads));

        $remembered = Request::create('/');
        $remembered->cookies->set('hibarr_scope_leads', '7:team');
        $this->assertSame('team', RecordScope::active($remembered, $viewer, Entity::Leads));

        // Another person's choice on a shared browser, or a pill the viewer no longer has, is ignored.
        $other = Request::create('/');
        $other->cookies->set('hibarr_scope_leads', '99:team');
        $this->assertSame('mine', RecordScope::active($other, $viewer, Entity::Leads));
        $gone = Request::create('/');
        $gone->cookies->set('hibarr_scope_leads', '7:all');
        $this->assertSame('mine', RecordScope::active($gone, $viewer, Entity::Leads));

        // Asking beats remembering; asking for a pill that is not offered falls back.
        $asked = Request::create('/', 'GET', ['record_scope' => 'mine']);
        $asked->cookies->set('hibarr_scope_leads', '7:team');
        $this->assertSame('mine', RecordScope::active($asked, $viewer, Entity::Leads));
        $this->assertSame('mine', RecordScope::active(Request::create('/', 'GET', ['record_scope' => 'all']), $viewer, Entity::Leads));
    }

    public function test_for_page_merges_the_pill_so_the_queries_filter_by_it(): void
    {
        $this->enable();
        $this->seedTeam(5, [7], ['leads_level' => 'view']);
        $request = Request::create('/');
        $request->cookies->set('hibarr_scope_leads', '7:team');

        $page = RecordScope::forPage($request, $this->user(7, 'owned'), Entity::Leads);

        $this->assertSame('team', $page['active']);
        $this->assertSame('team', $request->input('record_scope'));
        $this->assertSame('team', RecordScope::requested($request, $this->user(7, 'owned'), Entity::Leads));
        // A caller that never sent a pill (agent workspace, exports) stays unfiltered.
        $this->assertNull(RecordScope::requested(Request::create('/'), $this->user(7, 'owned'), Entity::Leads));
    }

    public function test_nothing_is_active_while_the_flag_is_off(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.record-scope-pills', false);
        $this->app->forgetInstance(RecordVisibility::class);

        $request = Request::create('/', 'GET', ['record_scope' => 'team']);
        $this->assertNull(RecordScope::forPage($request, $this->user(7, 'owned'), Entity::Leads));
        $this->assertNull(RecordScope::requested($request, $this->user(7, 'owned'), Entity::Leads));
        $this->assertNull(RecordScope::forTasksPage($request, $this->user(7, 'owned')));
    }

    public function test_tasks_pill_is_the_quick_filter_with_mine_as_default(): void
    {
        $this->enable();
        $this->seedTeam(5, [7], ['tasks_level' => 'view']);

        $request = Request::create('/');
        $page = RecordScope::forTasksPage($request, $this->user(7, 'owned'));
        $this->assertSame('mine', $page['active']);
        $this->assertSame('mine', $request->input('quick_filter'));

        $overdue = Request::create('/', 'GET', ['quick_filter' => 'overdue']);
        $this->assertSame('overdue', RecordScope::forTasksPage($overdue, $this->user(7, 'owned'))['active']);

        $team = Request::create('/');
        $team->cookies->set('hibarr_scope_tasks', '7:team');
        $this->assertSame('team', RecordScope::forTasksPage($team, $this->user(7, 'owned'))['active']);
    }

    public function test_deals_team_pill_lists_teammates_deals_and_never_mine(): void
    {
        $this->enable();
        $this->seedTeam(5, [7], ['deals_level' => 'view']);
        $this->seedDeal(1, agentUserId: 7, agentRowId: 1);   // mine
        $this->seedDeal(2, agentUserId: 5, agentRowId: 2);   // a teammate's
        $this->seedDeal(3, agentUserId: 99, agentRowId: 3);  // someone outside the team
        $this->seedDeal(4, agentUserId: 5, agentRowId: 4, participantUserIds: [7]); // a teammate's, but I am on it

        $viewer = $this->user(7, 'owned');
        $ids = function (string $scope) use ($viewer) {
            $q = Deal::query();
            DealAccess::applyRecordScope($q, $viewer, $scope);

            return $q->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        };

        $this->assertSame([1, 4], $ids('mine'));
        $this->assertSame([2], $ids('team'));
        $this->assertSame([1, 2, 3, 4], $ids('all'));
    }

    private function enable(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.lead-relationship-managers', true);
        $this->setFeatureFlag('crm.record-scope-pills', true);
        $this->app->forgetInstance(RecordVisibility::class);
    }

    private function user(int $id, string $viewScope): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;
        $user->setRelation('roles', collect());
        $user->shouldReceive('permission')->andReturnUsing(
            fn (string $permission) => str_starts_with($permission, 'view_') ? $viewScope : 'none'
        );

        return $user;
    }

    /** @param  list<int>  $participantUserIds */
    private function seedDeal(int $dealId, int $agentUserId, int $agentRowId, array $participantUserIds = []): void
    {
        foreach (array_merge([$agentUserId], $participantUserIds) as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert(['id' => $userId, 'company_id' => 1, 'name' => "User {$userId}", 'status' => 'active']);
            }
        }
        DB::table('lead_agents')->insert(['id' => $agentRowId, 'company_id' => 1, 'user_id' => $agentUserId]);
        DB::table('leads')->insert([
            'id' => 100 + $dealId, 'company_id' => 1, 'lead_owner' => $agentUserId, 'added_by' => $agentUserId, 'client_name' => "Lead {$dealId}",
        ]);
        DB::table('deals')->insert([
            'id' => $dealId, 'company_id' => 1, 'lead_id' => 100 + $dealId, 'agent_id' => $agentRowId,
            'added_by' => $agentUserId, 'name' => "Deal {$dealId}",
        ]);
        foreach ($participantUserIds as $userId) {
            DB::table('deal_participants')->insert(['deal_id' => $dealId, 'user_id' => $userId]);
        }
    }

    /**
     * @param  list<int>  $memberUserIds
     * @param  array<string, string>  $levels
     */
    private function seedTeam(int $leadUserId, array $memberUserIds, array $levels = []): void
    {
        DB::table('agent_teams')->insert(array_merge([
            'id' => 1, 'company_id' => 1, 'name' => 'Team 1',
            'leads_level' => 'hidden', 'deals_level' => 'hidden', 'tasks_level' => 'hidden',
            'calls_level' => 'hidden', 'meetings_level' => 'hidden',
        ], $levels));

        foreach (array_unique(array_merge([$leadUserId], $memberUserIds)) as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert(['id' => $userId, 'company_id' => 1, 'name' => "User {$userId}", 'status' => 'active']);
            }
            DB::table('agent_team_members')->insert([
                'company_id' => 1, 'team_id' => 1, 'user_id' => $userId,
                'role' => $userId === $leadUserId ? 'lead' : 'member',
            ]);
        }

        $this->app->forgetInstance(RecordVisibility::class);
    }
}
