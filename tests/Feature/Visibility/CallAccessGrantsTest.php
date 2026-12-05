<?php

namespace Tests\Feature\Visibility;

use App\Models\Lead;
use App\Models\User;
use App\Services\CallLog\CallLogService;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class CallAccessGrantsTest extends TestCase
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

    public function test_rm_of_lead_gets_lead_and_deal_ids_in_lead_scope(): void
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

        $lead = Lead::query()->findOrFail(10);
        $rm = $this->mockUser(20, 'owned');

        $scope = app(CallLogService::class)->leadScope($lead, $rm);

        $this->assertSame([10], $scope['lead_ids']);
        $this->assertSame([1], $scope['deal_ids']);
    }

    public function test_teammate_with_deals_view_gets_teammate_deals(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['deals_level' => 'view']);
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $lead = Lead::query()->findOrFail(10);
        $teammate = $this->mockUser(7, 'owned');

        $scope = app(CallLogService::class)->leadScope($lead, $teammate);

        $this->assertSame([10], $scope['lead_ids']);
        $this->assertSame([1], $scope['deal_ids']);
    }

    public function test_team_calls_level_gives_teammate_ids_only_with_the_flag_and_not_hidden(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7, 8], teamLevels: ['calls_level' => 'view']);
        $member = $this->mockUser(7, 'owned');

        $this->setFeatureFlag('crm.team-calls', false);
        $this->assertSame([], \App\Support\CallAccess::teamCallUserIds($member));

        $this->setFeatureFlag('crm.team-calls', true);
        $this->assertEqualsCanonicalizing([5, 8], \App\Support\CallAccess::teamCallUserIds($member));

        DB::table('agent_teams')->update(['calls_level' => 'hidden']);
        $this->app->forgetInstance(RecordVisibility::class);
        $this->assertSame([], \App\Support\CallAccess::teamCallUserIds($this->mockUser(7, 'owned')));
    }

    public function test_user_scope_mine_team_all(): void
    {
        $this->enableFlags();
        $this->setFeatureFlag('crm.team-calls', true);
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['calls_level' => 'view']);
        $member = $this->mockUser(7, 'owned');
        $member->shouldReceive('hasRole')->andReturn(false);
        $member->shouldReceive('permission')->with('manage_calls')->andReturn('none');

        $this->assertSame([7], \App\Support\CallAccess::resolveUserScope($member, null));
        $this->assertSame([7], \App\Support\CallAccess::resolveUserScope($member, 'all')); // not a call manager
        $this->assertSame([5], \App\Support\CallAccess::resolveUserScope($member, 'team'));
        $this->assertTrue(\App\Support\CallAccess::canOpenCallsPage($member));
    }

    public function test_outsider_gets_no_deal_ids(): void
    {
        $this->enableFlags();
        $this->seedDeal(dealId: 1, agentUserId: 5, leadId: 10);

        $lead = Lead::query()->findOrFail(10);
        $outsider = $this->mockUser(99, 'owned');

        $scope = app(CallLogService::class)->leadScope($lead, $outsider);

        $this->assertSame([10], $scope['lead_ids']);
        $this->assertSame([], $scope['deal_ids']);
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
    private function mockUser(int $id, string $viewDealsScope): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;
        $user->shouldReceive('permission')->with('view_deals')->andReturn($viewDealsScope);

        return $user;
    }

    /**
     * @param  list<int>  $participantUserIds
     * @param  list<int>  $watcherUserIds
     */
    private function seedDeal(
        int $dealId,
        int $agentUserId,
        int $leadId,
        int $agentRowId = 1,
        array $participantUserIds = [],
        array $watcherUserIds = [],
    ): void {
        if (! DB::table('users')->where('id', $agentUserId)->exists()) {
            DB::table('users')->insert([
                'id' => $agentUserId,
                'company_id' => 1,
                'name' => "User {$agentUserId}",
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
