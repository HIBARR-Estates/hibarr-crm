<?php

namespace Tests\Feature\Visibility;

use App\Models\DealFollowUp;
use App\Models\User;
use App\Services\MeetingVisibilityService;
use App\Services\Visibility\FollowUpAccess;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class FollowUpAccessTest extends TestCase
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

    public function test_teammate_view_level_sees_teammate_meeting_via_accessible_scope(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'view']);
        $this->seedMeeting(id: 1, addedBy: 5);

        $viewer = $this->mockUser(7);

        $this->assertEqualsCanonicalizing([5, 7], FollowUpAccess::addedByIds($viewer));
        $this->assertContains(1, $this->accessibleIds($viewer));
    }

    public function test_teammate_hidden_level_does_not_see_teammate_meeting(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'hidden']);
        $this->seedMeeting(id: 1, addedBy: 5);

        $viewer = $this->mockUser(7);

        $this->assertSame([7], FollowUpAccess::addedByIds($viewer));
        $this->assertNotContains(1, $this->accessibleIds($viewer));
    }

    public function test_manage_level_lets_an_added_role_edit_a_teammates_meeting_but_view_does_not(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7, 8], teamLevels: ['meetings_level' => 'manage']);
        $this->seedMeeting(id: 1, addedBy: 5);
        $meeting = DealFollowUp::findOrFail(1);

        $this->assertTrue(FollowUpAccess::ownsOrManages($meeting, $this->mockUser(7)));
        $this->assertFalse(FollowUpAccess::allows($meeting, $this->mockUser(7), \App\Services\Visibility\Ability::Owner));
        $this->assertFalse(FollowUpAccess::ownsOrManages($meeting, $this->mockUser(99)));

        DB::table('agent_teams')->update(['meetings_level' => 'view']);
        $this->app->forgetInstance(RecordVisibility::class);
        $this->assertFalse(FollowUpAccess::ownsOrManages($meeting, $this->mockUser(7)));
        $this->assertTrue(FollowUpAccess::allows($meeting, $this->mockUser(7), \App\Services\Visibility\Ability::View));
    }

    public function test_role_scoped_list_follows_the_view_follow_up_scope(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.meetings-role-scoped-list', true);
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'view']);
        $this->seedMeeting(id: 1, addedBy: 5); // teammate's
        $this->seedMeeting(id: 2, addedBy: 7); // mine
        $this->seedMeeting(id: 3, addedBy: 99); // stranger's

        foreach (['all' => [1, 2, 3], 'owned' => [1, 2], 'both' => [1, 2], 'added' => [2], 'none' => []] as $scope => $expected) {
            $viewer = $this->mockUser(7);
            $viewer->shouldReceive('permission')->with('view_lead_follow_up')->andReturn($scope);

            $this->assertEqualsCanonicalizing($expected, $this->accessibleIds($viewer), "role scope {$scope}");
        }
    }

    public function test_role_scoped_list_flag_off_keeps_todays_set_whatever_the_role(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'view']);
        $this->seedMeeting(id: 1, addedBy: 5);
        $this->seedMeeting(id: 3, addedBy: 99);

        $viewer = $this->mockUser(7);
        $viewer->shouldReceive('permission')->with('view_lead_follow_up')->andReturn('all');

        $this->assertSame([1], $this->accessibleIds($viewer));
    }

    public function test_team_lead_sees_all_members_meetings(): void
    {
        $this->enableFlags();
        $this->seedTeam(
            leadUserId: 1,
            memberUserIds: [2, 3],
            teamLevels: ['meetings_level' => 'hidden']
        );
        $this->seedMeeting(id: 10, addedBy: 2);
        $this->seedMeeting(id: 11, addedBy: 3);

        $lead = $this->mockUser(1);

        $this->assertEqualsCanonicalizing([1, 2, 3], FollowUpAccess::addedByIds($lead));
        $this->assertEqualsCanonicalizing([10, 11], $this->accessibleIds($lead));
    }

    public function test_all_permission_call_site_skips_added_by_filter(): void
    {
        // 'all' leaves the query unfiltered at call sites; FollowUpAccess still
        // returns me + teammates but callers only apply whereIn when scope is added.
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'view']);
        $this->seedMeeting(id: 1, addedBy: 5);
        $this->seedMeeting(id: 2, addedBy: 99);

        $viewer = $this->mockUser(7);
        $ids = FollowUpAccess::addedByIds($viewer);

        $allQuery = DealFollowUp::query();
        $this->assertEqualsCanonicalizing([1, 2], $allQuery->pluck('id')->map(fn ($id) => (int) $id)->all());

        $addedQuery = DealFollowUp::query()->whereIn('added_by', $ids);
        $this->assertEqualsCanonicalizing([1], $addedQuery->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_personal_scope_visible_to_user_excludes_teammate_creator(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'view']);
        $this->seedMeeting(id: 1, addedBy: 5);
        $this->seedMeeting(id: 2, addedBy: 7, participants: [5]);

        $personal = MeetingVisibilityService::scopeVisibleToUser(DealFollowUp::query(), 7)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->assertEqualsCanonicalizing([2], $personal);
        $this->assertNotContains(1, $personal);
    }

    public function test_raw_sql_placeholder_count_matches_bindings(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7, 8], teamLevels: ['meetings_level' => 'view']);

        $viewer = $this->mockUser(7);
        $ids = FollowUpAccess::addedByIds($viewer);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $bindings = [];
        array_push($bindings, ...$ids);

        $this->assertSame(substr_count($placeholders, '?'), count($bindings));
        $this->assertEqualsCanonicalizing([5, 7, 8], $ids);
        $this->assertSame('?,?,?', $placeholders);
    }

    public function test_participant_of_teammate_meeting_visible_via_accessible_scope(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['meetings_level' => 'view']);
        // Outsider created; teammate 5 is a participant — accessible expands JSON for mates.
        $this->seedMeeting(id: 1, addedBy: 99, participants: [5]);

        $viewer = $this->mockUser(7);

        $this->assertContains(1, $this->accessibleIds($viewer));
        $this->assertNotContains(1, MeetingVisibilityService::scopeVisibleToUser(DealFollowUp::query(), 7)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all());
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
    private function mockUser(int $id): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;

        return $user;
    }

    /**
     * @return list<int>
     */
    private function accessibleIds(User $user): array
    {
        return MeetingVisibilityService::scopeAccessibleToUser(DealFollowUp::query(), $user)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $participants
     */
    private function seedMeeting(int $id, int $addedBy, array $participants = []): void
    {
        if (! DB::table('users')->where('id', $addedBy)->exists()) {
            DB::table('users')->insert([
                'id' => $addedBy,
                'company_id' => 1,
                'name' => "User {$addedBy}",
                'status' => 'active',
            ]);
        }

        DB::table('lead_follow_up')->insert([
            'id' => $id,
            'company_id' => 1,
            'added_by' => $addedBy,
            'participants' => $participants === [] ? null : json_encode($participants),
            'status' => 'scheduled',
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
