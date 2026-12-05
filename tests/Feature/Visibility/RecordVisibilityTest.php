<?php

namespace Tests\Feature\Visibility;

use App\Models\AgentTeam;
use App\Models\AgentTeamMember;
use App\Services\Visibility\Ability;
use App\Services\Visibility\Entity;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class RecordVisibilityTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    private RecordVisibility $visibility;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildVisibilitySchema();
        $this->visibility = app(RecordVisibility::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_flag_off_returns_empty_teammate_ids_even_when_member_in_team(): void
    {
        $this->setFeatureFlag('crm.agent-teams', false);
        $this->seedTeam(companyId: 1, teamId: 1, leadUserId: 1, memberUserIds: [2, 3]);

        $this->assertSame([], $this->visibility->teammateIds(2, Entity::Leads, Ability::View));
    }

    public function test_no_team_returns_empty_teammate_ids(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        DB::table('users')->insert(['id' => 10, 'company_id' => 1, 'name' => 'Solo', 'status' => 'active']);

        $this->assertSame([], $this->visibility->teammateIds(10, Entity::Leads, Ability::View));
    }

    public function test_team_lead_sees_all_members_at_manage_even_when_defaults_are_hidden(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(
            companyId: 1,
            teamId: 1,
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

        foreach (Entity::cases() as $entity) {
            $this->assertEqualsCanonicalizing(
                [2, 3],
                $this->visibility->teammateIds(1, $entity, Ability::Manage),
                "Lead should manage teammates for {$entity->value}"
            );
        }
    }

    public function test_member_with_team_default_view_can_view_but_not_manage(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(
            companyId: 1,
            teamId: 1,
            leadUserId: 1,
            memberUserIds: [2, 3],
            teamLevels: ['leads_level' => 'view']
        );

        $this->assertEqualsCanonicalizing(
            [1, 3],
            $this->visibility->teammateIds(2, Entity::Leads, Ability::View)
        );
        $this->assertSame([], $this->visibility->teammateIds(2, Entity::Leads, Ability::Manage));
    }

    public function test_member_override_beats_team_default(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(
            companyId: 1,
            teamId: 1,
            leadUserId: 1,
            memberUserIds: [2, 3],
            teamLevels: ['leads_level' => 'hidden']
        );

        AgentTeamMember::query()->where('user_id', 2)->update(['leads_level' => 'manage']);
        app()->forgetInstance(RecordVisibility::class);
        $visibility = app(RecordVisibility::class);

        $this->assertEqualsCanonicalizing(
            [1, 3],
            $visibility->teammateIds(2, Entity::Leads, Ability::Manage)
        );

        AgentTeamMember::query()->where('user_id', 3)->update(['leads_level' => 'hidden']);
        // Team default for a fresh member would be view — override hidden wins.
        AgentTeam::query()->where('id', 1)->update(['leads_level' => 'view']);
        app()->forgetInstance(RecordVisibility::class);
        $visibility = app(RecordVisibility::class);

        $this->assertSame([], $visibility->teammateIds(3, Entity::Leads, Ability::View));
    }

    public function test_owner_ability_always_returns_empty(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(companyId: 1, teamId: 1, leadUserId: 1, memberUserIds: [2], teamLevels: [
            'leads_level' => 'manage',
        ]);

        $this->assertSame([], $this->visibility->teammateIds(1, Entity::Leads, Ability::Owner));
        $this->assertSame([], $this->visibility->teammateIds(2, Entity::Leads, Ability::Owner));
    }

    public function test_viewer_id_never_in_result(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(companyId: 1, teamId: 1, leadUserId: 1, memberUserIds: [2, 3], teamLevels: [
            'leads_level' => 'view',
        ]);

        $ids = $this->visibility->teammateIds(2, Entity::Leads, Ability::View);

        $this->assertNotContains(2, $ids);
        $this->assertEqualsCanonicalizing([1, 3], $ids);
    }

    public function test_managed_lead_ids_respects_rm_flag_and_user(): void
    {
        DB::table('lead_relationship_managers')->insert([
            ['id' => 1, 'company_id' => 1, 'lead_id' => 10, 'user_id' => 5, 'source' => 'manual', 'can_see_commission' => 1],
            ['id' => 2, 'company_id' => 1, 'lead_id' => 11, 'user_id' => 5, 'source' => 'manual', 'can_see_commission' => 1],
            ['id' => 3, 'company_id' => 1, 'lead_id' => 12, 'user_id' => 6, 'source' => 'manual', 'can_see_commission' => 1],
        ]);

        $this->setFeatureFlag('crm.lead-relationship-managers', true);
        $this->assertEqualsCanonicalizing(
            [10, 11],
            $this->visibility->managedLeadIds(5)->pluck('lead_id')->all()
        );

        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        app()->forgetInstance(RecordVisibility::class);
        $visibility = app(RecordVisibility::class);
        $this->assertSame([], $visibility->managedLeadIds(5)->pluck('lead_id')->all());
    }

    public function test_team_of_is_memoised(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(companyId: 1, teamId: 1, leadUserId: 1, memberUserIds: [2], teamLevels: [
            'leads_level' => 'view',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->visibility->teamOf(2);
        $firstCount = count(DB::getQueryLog());

        $this->visibility->teamOf(2);
        $secondCount = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertGreaterThan(0, $firstCount);
        $this->assertSame($firstCount, $secondCount, 'Second teamOf call should add no queries');
    }

    public function test_other_company_team_members_are_not_returned(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->seedTeam(companyId: 1, teamId: 1, leadUserId: 1, memberUserIds: [2], teamLevels: [
            'leads_level' => 'view',
        ]);
        $this->seedTeam(companyId: 2, teamId: 2, leadUserId: 10, memberUserIds: [11], teamLevels: [
            'leads_level' => 'view',
        ], startUserIdsFresh: false);

        $ids = $this->visibility->teammateIds(2, Entity::Leads, Ability::View);

        $this->assertEqualsCanonicalizing([1], $ids);
        $this->assertNotContains(10, $ids);
        $this->assertNotContains(11, $ids);
    }

    /**
     * @param  list<int>  $memberUserIds
     * @param  array<string, string>  $teamLevels
     */
    private function seedTeam(
        int $companyId,
        int $teamId,
        int $leadUserId,
        array $memberUserIds,
        array $teamLevels = [],
        bool $startUserIdsFresh = true,
    ): void {
        $defaults = [
            'leads_level' => 'hidden',
            'deals_level' => 'hidden',
            'tasks_level' => 'hidden',
            'calls_level' => 'hidden',
            'meetings_level' => 'hidden',
        ];

        DB::table('agent_teams')->insert(array_merge([
            'id' => $teamId,
            'company_id' => $companyId,
            'name' => "Team {$teamId}",
        ], $defaults, $teamLevels));

        $allUserIds = array_values(array_unique(array_merge([$leadUserId], $memberUserIds)));
        foreach ($allUserIds as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert([
                    'id' => $userId,
                    'company_id' => $companyId,
                    'name' => "User {$userId}",
                    'status' => 'active',
                ]);
            }

            DB::table('agent_team_members')->insert([
                'company_id' => $companyId,
                'team_id' => $teamId,
                'user_id' => $userId,
                'role' => $userId === $leadUserId ? 'lead' : 'member',
            ]);
        }

        unset($startUserIdsFresh); // reserved for callers; uniqueness is by id
    }
}
