<?php

namespace Tests\Feature\Visibility;

use App\Models\Lead;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\Visibility\LeadAccess;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class LeadAccessTest extends TestCase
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

    public function test_owner_can_view_and_is_in_scope(): void
    {
        $this->enableFlags();
        $this->insertLead(1, owner: 5, addedBy: 6);

        $user = $this->mockUser(5, 'owned');
        $lead = Lead::query()->findOrFail(1);

        $this->assertTrue($this->checkView($user, $lead));
        $this->assertContains(1, $this->scopedIds($user));
    }

    public function test_outsider_denied_and_excluded(): void
    {
        $this->enableFlags();
        $this->insertLead(1, owner: 5, addedBy: 6);

        $user = $this->mockUser(99, 'owned');
        $lead = Lead::query()->findOrFail(1);

        $this->assertFalse($this->checkView($user, $lead));
        $this->assertNotContains(1, $this->scopedIds($user));
    }

    public function test_rm_of_lead_can_view_and_is_included(): void
    {
        $this->enableFlags();
        $this->insertLead(1, owner: 5, addedBy: 6);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 1,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $user = $this->mockUser(20, 'owned');
        $lead = Lead::query()->findOrFail(1);

        $this->assertTrue($this->checkView($user, $lead));
        $this->assertContains(1, $this->scopedIds($user));
    }

    public function test_teammate_view_level_allows_view_denies_edit(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'view']);
        $this->insertLead(1, owner: 5, addedBy: 6);

        $viewer = $this->mockUser(7, 'owned');
        $editor = $this->mockUser(7, 'owned', 'edit_lead');
        $lead = Lead::query()->findOrFail(1);

        $this->assertTrue($this->checkView($viewer, $lead));
        $this->assertFalse($this->checkAccess($editor, 'edit_lead', $lead));
        $this->assertContains(1, $this->scopedIds($viewer));
    }

    public function test_teammate_manage_level_allows_edit(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'manage']);
        $this->insertLead(1, owner: 5, addedBy: 6);

        $editor = $this->mockUser(7, 'owned', 'edit_lead');
        $lead = Lead::query()->findOrFail(1);

        $this->assertTrue($this->checkAccess($editor, 'edit_lead', $lead));
        $this->assertContains(1, $this->scopedIds($this->mockUser(7, 'owned')));
    }

    public function test_team_lead_can_view_and_edit_all_members_leads(): void
    {
        $this->enableFlags();
        $this->seedTeam(
            leadUserId: 1,
            memberUserIds: [2, 3],
            teamLevels: [
                'leads_level' => 'hidden',
                'deals_level' => 'hidden',
                'tasks_level' => 'hidden',
                'calls_level' => 'hidden',
                'meetings_level' => 'hidden',
            ]
        );
        $this->insertLead(10, owner: 2, addedBy: 2);
        $this->insertLead(11, owner: 3, addedBy: 3);

        $teamLead = $this->mockUser(1, 'owned');
        $teamLeadEdit = $this->mockUser(1, 'owned', 'edit_lead');

        $this->assertTrue($this->checkView($teamLead, Lead::query()->findOrFail(10)));
        $this->assertTrue($this->checkView($teamLead, Lead::query()->findOrFail(11)));
        $this->assertTrue($this->checkAccess($teamLeadEdit, 'edit_lead', Lead::query()->findOrFail(10)));
        $this->assertEqualsCanonicalizing([10, 11], $this->scopedIds($teamLead));
    }

    public function test_delete_denied_for_grants_except_owner(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'manage']);
        $this->insertLead(1, owner: 5, addedBy: 6);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 1,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $lead = Lead::query()->findOrFail(1);

        $this->assertTrue($this->checkAccess($this->mockUser(5, 'owned', 'delete_lead'), 'delete_lead', $lead));
        $this->assertFalse($this->checkAccess($this->mockUser(7, 'owned', 'delete_lead'), 'delete_lead', $lead));
        $this->assertFalse($this->checkAccess($this->mockUser(20, 'owned', 'delete_lead'), 'delete_lead', $lead));
        $this->assertFalse($this->checkAccess($this->mockUser(1, 'owned', 'delete_lead'), 'delete_lead', $lead));
    }

    public function test_role_none_denies_even_team_lead_and_rm(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 1, memberUserIds: [2], teamLevels: ['leads_level' => 'manage']);
        $this->insertLead(1, owner: 2, addedBy: 2);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 1,
            'user_id' => 1,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $none = $this->mockUser(1, 'none');
        $lead = Lead::query()->findOrFail(1);

        $this->assertFalse($this->checkView($none, $lead));
        $this->assertSame([], $this->scopedIds($none));
    }

    public function test_role_added_only_added_by_no_grants(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'manage']);
        $this->insertLead(1, owner: 5, addedBy: 6);
        $this->insertLead(2, owner: 5, addedBy: 7);

        $user = $this->mockUser(7, 'added');

        $this->assertFalse($this->checkView($user, Lead::query()->findOrFail(1)));
        $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(2)));
        $this->assertEqualsCanonicalizing([2], $this->scopedIds($user));
    }

    public function test_role_both_owner_or_added_or_grants(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'view']);
        $this->insertLead(1, owner: 7, addedBy: 99); // owned by viewer
        $this->insertLead(2, owner: 5, addedBy: 7); // added by viewer
        $this->insertLead(3, owner: 5, addedBy: 99); // grant via teammate owner
        $this->insertLead(4, owner: 99, addedBy: 98); // outsider

        $user = $this->mockUser(7, 'both');

        $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(1)));
        $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(2)));
        $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(3)));
        $this->assertFalse($this->checkView($user, Lead::query()->findOrFail(4)));
        $this->assertEqualsCanonicalizing([1, 2, 3], $this->scopedIds($user));
    }

    public function test_flags_off_identical_to_legacy(): void
    {
        $this->setFeatureFlag('crm.agent-teams', false);
        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        app()->forgetInstance(RecordVisibility::class);

        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'manage']);
        $this->insertLead(1, owner: 5, addedBy: 6);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 1,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $teammate = $this->mockUser(7, 'owned');
        $rm = $this->mockUser(20, 'owned');
        $owner = $this->mockUser(5, 'owned');
        $lead = Lead::query()->findOrFail(1);

        $this->assertTrue($this->checkView($owner, $lead));
        $this->assertFalse($this->checkView($teammate, $lead));
        $this->assertFalse($this->checkView($rm, $lead));
        $this->assertEqualsCanonicalizing([1], $this->scopedIds($owner));
        $this->assertSame([], $this->scopedIds($teammate));
        $this->assertSame([], $this->scopedIds($rm));
    }

    public function test_apply_scope_ands_with_existing_company_filter(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['leads_level' => 'view']);
        $this->insertLead(1, owner: 5, addedBy: 6, companyId: 1);
        $this->insertLead(2, owner: 5, addedBy: 6, companyId: 2);

        $user = $this->mockUser(7, 'owned');
        $query = Lead::query()->where('company_id', 1);
        PermissionService::applyScope($query, $user, 'view_lead', [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);

        $sql = strtolower($query->toSql());
        $this->assertMatchesRegularExpression('/\(.*lead_owner.*or.*\)/s', $sql);
        $this->assertEqualsCanonicalizing([1], $query->pluck('id')->all());
    }

    public function test_referrer_can_view_referred_lead_and_it_is_in_the_list_scope(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 5, addedBy: 6, referredBy: 40);
        $this->insertLead(2, owner: 5, addedBy: 6);

        foreach (['added', 'owned', 'both'] as $scope) {
            $user = $this->mockUser(30, $scope);
            $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(1)), $scope);
            $this->assertFalse($this->checkView($user, Lead::query()->findOrFail(2)), $scope);
            $this->assertSame([1], $this->listScopedIds($user, $scope), $scope);
        }
    }

    public function test_referrer_can_view_a_lead_loaded_without_the_referral_column(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 5, addedBy: 6, referredBy: 40);

        $partial = Lead::query()->select(['id', 'company_id', 'lead_owner', 'added_by'])->findOrFail(1);

        $this->assertTrue($this->checkView($this->mockUser(30, 'owned'), $partial));
    }

    public function test_referral_grant_is_view_only(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 5, addedBy: 6, referredBy: 40);
        $lead = Lead::query()->findOrFail(1);

        $this->assertFalse($this->checkAccess($this->mockUser(30, 'owned', 'edit_lead'), 'edit_lead', $lead));
        $this->assertFalse($this->checkAccess($this->mockUser(30, 'owned', 'delete_lead'), 'delete_lead', $lead));
    }

    public function test_referral_grant_off_by_flag(): void
    {
        $this->enableFlags();
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 5, addedBy: 6, referredBy: 40);
        $lead = Lead::query()->findOrFail(1);

        $this->setFeatureFlag('crm.lead-referrer-access', false);
        $this->assertFalse($this->checkView($this->mockUser(30, 'owned'), $lead));
        $this->assertFalse($this->checkView($this->mockUser(30, 'added'), $lead));
        $this->assertSame([], $this->listScopedIds($this->mockUser(30, 'owned')));
    }

    public function test_added_scope_sees_added_and_referred_leads_only(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 5, addedBy: 6, referredBy: 40); // referred by viewer
        $this->insertLead(2, owner: 5, addedBy: 30); // added by viewer
        $this->insertLead(3, owner: 30, addedBy: 6); // owned, but scope is added
        $this->insertLead(4, owner: 5, addedBy: 6); // outsider

        $user = $this->mockUser(30, 'added');

        $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(1)));
        $this->assertTrue($this->checkView($user, Lead::query()->findOrFail(2)));
        $this->assertFalse($this->checkView($user, Lead::query()->findOrFail(3)));
        $this->assertFalse($this->checkView($user, Lead::query()->findOrFail(4)));
        $this->assertEqualsCanonicalizing([1, 2], $this->listScopedIds($user, 'added'));
    }

    public function test_list_scope_keeps_the_referral_inside_the_scope_group(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 5, addedBy: 6, referredBy: 40, companyId: 1);
        $this->insertLead(2, owner: 5, addedBy: 6, referredBy: 40, companyId: 2);
        $this->insertLead(3, owner: 30, addedBy: 6, companyId: 2);

        foreach (['added', 'owned', 'both'] as $scope) {
            // A where that comes before the scope must still hold for the referred rows.
            $query = Lead::query()->where('leads.company_id', 1);
            LeadAccess::applyListScope($query, $this->mockUser(30, $scope), $scope);

            $this->assertSame([1], $query->pluck('id')->map(fn ($id) => (int) $id)->all(), $scope);
        }
    }

    public function test_list_scope_lists_nothing_without_a_view_scope(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.lead-referrer-access', true);
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 30]);
        $this->insertLead(1, owner: 30, addedBy: 30, referredBy: 40, companyId: 1);
        $this->insertLead(2, owner: 5, addedBy: 6, companyId: 1);

        foreach (['none', '', 'unexpected'] as $scope) {
            $this->assertSame([], $this->listScopedIds($this->mockUser(30, $scope), $scope), $scope);
        }
        $this->assertEqualsCanonicalizing([1, 2], $this->listScopedIds($this->mockUser(30, 'all'), 'all'));
    }

    /**
     * The Leads list's scope, as LeadService::applyPermissionScope() applies it.
     *
     * @return list<int>
     */
    private function listScopedIds(User $user, string $scope = 'owned'): array
    {
        $query = Lead::query();
        LeadAccess::applyListScope($query, $user, $scope);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function enableFlags(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.lead-relationship-managers', true);
        app()->forgetInstance(RecordVisibility::class);
    }

    /**
     * @return User&\Mockery\MockInterface
     */
    private function mockUser(int $id, string $scope, string $permission = 'view_lead'): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;
        $user->shouldReceive('permission')->with($permission)->andReturn($scope);

        return $user;
    }

    private function checkView(User $user, Lead $lead): bool
    {
        return $this->checkAccess($user, 'view_lead', $lead);
    }

    private function checkAccess(User $user, string $permission, Lead $lead): bool
    {
        return PermissionService::checkAccess($user, $permission, $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ])['canAccess'];
    }

    /**
     * @return list<int>
     */
    private function scopedIds(User $user): array
    {
        $query = Lead::query();
        PermissionService::applyScope($query, $user, 'view_lead', [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function insertLead(int $id, int $owner, int $addedBy, int $companyId = 1, ?int $referredBy = null): void
    {
        DB::table('leads')->insert([
            'id' => $id,
            'company_id' => $companyId,
            'lead_owner' => $owner,
            'added_by' => $addedBy,
            'client_name' => "Lead {$id}",
            'referred_by_agent_id' => $referredBy,
        ]);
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

        DB::table('agent_teams')->insert(array_merge([
            'id' => 1,
            'company_id' => 1,
            'name' => 'Team 1',
        ], $defaults, $teamLevels));

        foreach (array_values(array_unique(array_merge([$leadUserId], $memberUserIds))) as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert([
                    'id' => $userId,
                    'company_id' => 1,
                    'name' => "User {$userId}",
                    'status' => 'active',
                ]);
            }
            DB::table('agent_team_members')->insert([
                'company_id' => 1,
                'team_id' => 1,
                'user_id' => $userId,
                'role' => $userId === $leadUserId ? 'lead' : 'member',
            ]);
        }
    }
}
