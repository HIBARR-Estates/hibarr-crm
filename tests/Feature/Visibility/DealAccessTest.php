<?php

namespace Tests\Feature\Visibility;

use App\Models\Deal;
use App\Models\User;
use App\Services\Visibility\Ability;
use App\Services\Visibility\DealAccess;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class DealAccessTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_agent_has_team_member_access_and_visibility(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertTrue($deal->hasTeamMemberAccess(5));
        $this->assertTrue($deal->isVisibleToUser(5));
    }

    public function test_participant_has_team_member_access(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10, participantUserIds: [8]);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants'])->findOrFail(1);

        $this->assertTrue($deal->hasTeamMemberAccess(8));
        $this->assertTrue($deal->isVisibleToUser(8));
    }

    public function test_watcher_can_view_but_not_team_member_access(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10, watcherUserIds: [7]);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertFalse($deal->hasTeamMemberAccess(7));
        $this->assertTrue($deal->isVisibleToUser(7));
    }

    public function test_outsider_denied(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertFalse($deal->hasTeamMemberAccess(99));
        $this->assertFalse($deal->isVisibleToUser(99));
    }

    public function test_rm_of_deal_lead_can_view_and_edit(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 10,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertTrue($deal->hasTeamMemberAccess(20));
        $this->assertTrue($deal->isVisibleToUser(20));
    }

    public function test_teammate_view_level_allows_view_denies_edit(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['deals_level' => 'view']);
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertFalse($deal->hasTeamMemberAccess(7));
        $this->assertTrue($deal->isVisibleToUser(7));
    }

    public function test_teammate_manage_level_allows_edit(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['deals_level' => 'manage']);
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertTrue($deal->hasTeamMemberAccess(7));
        $this->assertTrue($deal->isVisibleToUser(7));
    }

    public function test_team_lead_sees_all_members_deals(): void
    {
        $this->enableFlags();
        $this->seedTeam(
            leadUserId: 1,
            memberUserIds: [2, 3],
            teamLevels: ['deals_level' => 'hidden']
        );
        $this->seedDeal(dealId: 10, agentUserId: 2, leadId: 100, agentRowId: 2);
        $this->seedDeal(dealId: 11, agentUserId: 3, leadId: 101, agentRowId: 3);

        $dealA = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(10);
        $dealB = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(11);

        $this->assertTrue($dealA->hasTeamMemberAccess(1));
        $this->assertTrue($dealB->hasTeamMemberAccess(1));
        $this->assertTrue($dealA->isVisibleToUser(1));
        $this->assertTrue($dealB->isVisibleToUser(1));
    }

    public function test_role_none_does_not_grant_via_deal_access_alone(): void
    {
        // DealAccess itself does not read role; PermissionService does. Assert grants
        // still require Manage/View ability paths — Owner ability never grants.
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['deals_level' => 'manage']);
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants'])->findOrFail(1);

        $this->assertFalse(DealAccess::allows($deal, 7, Ability::Owner));
        $this->assertFalse(DealAccess::allows($deal, 5, Ability::Owner));
    }

    public function test_delete_path_has_no_deal_access_grant(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['deals_level' => 'manage']);
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 10,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants'])->findOrFail(1);

        $this->assertFalse(DealAccess::allows($deal, 7, Ability::Owner));
        $this->assertFalse(DealAccess::allows($deal, 20, Ability::Owner));
        $this->assertFalse(DealAccess::allows($deal, 5, Ability::Owner));
    }

    public function test_flags_off_identical_to_legacy(): void
    {
        $this->setFeatureFlag('crm.agent-teams', false);
        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        app()->forgetInstance(RecordVisibility::class);

        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['deals_level' => 'manage']);
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10, watcherUserIds: [9]);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 10,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $deal = Deal::query()->with(['leadAgent', 'dealParticipants', 'dealWatchers'])->findOrFail(1);

        $this->assertTrue($deal->hasTeamMemberAccess(5));
        $this->assertFalse($deal->hasTeamMemberAccess(7));
        $this->assertFalse($deal->hasTeamMemberAccess(20));
        $this->assertFalse($deal->hasTeamMemberAccess(9));
        $this->assertTrue($deal->isVisibleToUser(9));
        $this->assertFalse($deal->isVisibleToUser(7));
        $this->assertFalse($deal->isVisibleToUser(20));
    }

    public function test_apply_owned_view_includes_watcher_branch_manage_does_not(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10, watcherUserIds: [7]);

        /** @var User&\Mockery\MockInterface $watcher */
        $watcher = Mockery::mock(User::class)->makePartial();
        $watcher->id = 7;

        $viewQuery = Deal::query();
        DealAccess::applyOwned($viewQuery, $watcher, Ability::View);
        $viewSql = strtolower($viewQuery->toSql());
        $this->assertStringContainsString('deal_watchers', $viewSql);
        $this->assertContains(1, $viewQuery->pluck('id')->all());

        $manageQuery = Deal::query();
        DealAccess::applyOwned($manageQuery, $watcher, Ability::Manage);
        $manageSql = strtolower($manageQuery->toSql());
        $this->assertStringNotContainsString('deal_watchers', $manageSql);
        $this->assertNotContains(1, $manageQuery->pluck('id')->all());
    }

    private function enableFlags(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.lead-relationship-managers', true);
        app()->forgetInstance(RecordVisibility::class);
    }

    /**
     * @param  list<int>  $participantUserIds
     * @param  list<int>  $watcherUserIds
     */
    private function seedDeal(
        int $dealId,
        int $agentUserId,
        int $leadId,
        array $participantUserIds = [],
        array $watcherUserIds = [],
        int $agentRowId = 1,
    ): void {
        if (! DB::table('users')->where('id', $agentUserId)->exists()) {
            DB::table('users')->insert([
                'id' => $agentUserId,
                'company_id' => 1,
                'name' => "Agent {$agentUserId}",
                'status' => 'active',
            ]);
        }

        if (! DB::table('lead_agents')->where('id', $agentRowId)->exists()) {
            DB::table('lead_agents')->insert([
                'id' => $agentRowId,
                'company_id' => 1,
                'user_id' => $agentUserId,
            ]);
        }

        if (! DB::table('leads')->where('id', $leadId)->exists()) {
            DB::table('leads')->insert([
                'id' => $leadId,
                'company_id' => 1,
                'lead_owner' => $agentUserId,
                'added_by' => $agentUserId,
                'client_name' => "Lead {$leadId}",
            ]);
        }

        DB::table('deals')->insert([
            'id' => $dealId,
            'company_id' => 1,
            'lead_id' => $leadId,
            'agent_id' => $agentRowId,
            'added_by' => $agentUserId,
            'name' => "Deal {$dealId}",
        ]);

        foreach ($participantUserIds as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert([
                    'id' => $userId,
                    'company_id' => 1,
                    'name' => "User {$userId}",
                    'status' => 'active',
                ]);
            }
            DB::table('deal_participants')->insert([
                'deal_id' => $dealId,
                'user_id' => $userId,
            ]);
        }

        foreach ($watcherUserIds as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert([
                    'id' => $userId,
                    'company_id' => 1,
                    'name' => "User {$userId}",
                    'status' => 'active',
                ]);
            }
            DB::table('deal_watchers')->insert([
                'deal_id' => $dealId,
                'user_id' => $userId,
            ]);
        }
    }

    /**
     * @param  list<int>  $memberUserIds
     * @param  array<string, string>  $teamLevels
     */
    private function seedTeam(int $leadUserId, array $memberUserIds, array $teamLevels = []): void
    {
        $defaults = [
            'leads_level' => 'hidden',
            'deals_level' => 'hidden',
            'tasks_level' => 'hidden',
            'calls_level' => 'hidden',
            'meetings_level' => 'hidden',
        ];

        if (! DB::table('agent_teams')->where('id', 1)->exists()) {
            DB::table('agent_teams')->insert(array_merge([
                'id' => 1,
                'company_id' => 1,
                'name' => 'Team 1',
            ], $defaults, $teamLevels));
        } else {
            DB::table('agent_teams')->where('id', 1)->update(array_merge($defaults, $teamLevels));
        }

        foreach (array_values(array_unique(array_merge([$leadUserId], $memberUserIds))) as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert([
                    'id' => $userId,
                    'company_id' => 1,
                    'name' => "User {$userId}",
                    'status' => 'active',
                ]);
            }
            if (! DB::table('agent_team_members')->where('user_id', $userId)->exists()) {
                DB::table('agent_team_members')->insert([
                    'company_id' => 1,
                    'team_id' => 1,
                    'user_id' => $userId,
                    'role' => $userId === $leadUserId ? 'lead' : 'member',
                ]);
            }
        }
    }
}
