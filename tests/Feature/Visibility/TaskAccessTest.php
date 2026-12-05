<?php

namespace Tests\Feature\Visibility;

use App\Models\Deal;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskVisibilityService;
use App\Services\Visibility\Ability;
use App\Services\Visibility\RecordVisibility;
use App\Services\Visibility\TaskAccess;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class TaskAccessTest extends TestCase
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

    public function test_assignee_can_view(): void
    {
        $this->enableFlags();
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 6);

        $task = Task::query()->with('users')->findOrFail(1);
        $user = $this->mockUser(5);

        $this->assertTrue(TaskAccess::allows($task, $user, Ability::View));
        $this->assertTrue(TaskVisibilityService::userCanViewTask($task, $user, 'owned', [5]));
        $this->assertContains(1, $this->scopedIds($user));
    }

    public function test_creator_added_scope_not_owned_grant(): void
    {
        $this->enableFlags();
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 6);

        $task = Task::query()->with('users')->findOrFail(1);
        $creator = $this->mockUser(6);

        $this->assertFalse(TaskAccess::allows($task, $creator, Ability::View));
        $this->assertTrue(TaskVisibilityService::userCanViewTask($task, $creator, 'added', [5]));
        $this->assertTrue(TaskVisibilityService::userCanViewTask($task, $creator, 'owned', [5])); // assigner early-return
        $this->assertNotContains(1, $this->scopedIds($creator)); // applyOwned is assignee-only
    }

    public function test_outsider_denied(): void
    {
        $this->enableFlags();
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 6);

        $task = Task::query()->with('users')->findOrFail(1);
        $outsider = $this->mockUser(99);

        $this->assertFalse(TaskAccess::allows($task, $outsider, Ability::View));
        $this->assertFalse(TaskVisibilityService::userCanViewTask($task, $outsider, 'owned', [5]));
        $this->assertNotContains(1, $this->scopedIds($outsider));
    }

    public function test_teammate_view_level_allows_view_denies_manage(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['tasks_level' => 'view']);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);

        $task = Task::query()->with('users')->findOrFail(1);
        $teammate = $this->mockUser(7);

        $this->assertTrue(TaskAccess::allows($task, $teammate, Ability::View));
        $this->assertFalse(TaskAccess::allows($task, $teammate, Ability::Manage));
        $this->assertContains(1, $this->scopedIds($teammate));
    }

    public function test_teammate_manage_level_allows_manage(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['tasks_level' => 'manage']);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);

        $task = Task::query()->with('users')->findOrFail(1);
        $teammate = $this->mockUser(7);

        $this->assertTrue(TaskAccess::allows($task, $teammate, Ability::Manage));
    }

    public function test_list_scope_adds_teammate_tasks_only_for_owned_and_both_roles(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['tasks_level' => 'view']);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5); // teammate's
        $this->seedTask(taskId: 2, assigneeIds: [7], addedBy: 7); // mine
        $this->seedTask(taskId: 3, assigneeIds: [99], addedBy: 99); // stranger's

        foreach (['owned' => [1, 2], 'both' => [1, 2], 'added' => [2]] as $role => $expected) {
            $user = $this->mockUser(7);
            $user->shouldReceive('permission')->with('view_tasks')->andReturn($role);

            $query = Task::query();
            TaskVisibilityService::scopeListable($query, $user);

            $this->assertEqualsCanonicalizing(
                $expected,
                $query->pluck('id')->map(fn ($id) => (int) $id)->all(),
                "role scope {$role}"
            );
        }
    }

    public function test_list_scope_is_the_personal_set_when_both_flags_are_off(): void
    {
        $this->setFeatureFlag('crm.agent-teams', false);
        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        app()->forgetInstance(RecordVisibility::class);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);
        $this->seedTask(taskId: 2, assigneeIds: [7], addedBy: 7);

        $user = $this->mockUser(7);
        $user->shouldReceive('permission')->with('view_tasks')->andReturn('owned');

        $query = Task::query();
        TaskVisibilityService::scopeListable($query, $user);

        $this->assertSame([2], $query->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_team_lead_sees_members_tasks(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 1, memberUserIds: [2, 3], teamLevels: ['tasks_level' => 'hidden']);
        $this->seedTask(taskId: 10, assigneeIds: [2], addedBy: 2);
        $this->seedTask(taskId: 11, assigneeIds: [3], addedBy: 3);

        $teamLead = $this->mockUser(1);

        $this->assertTrue(TaskAccess::allows(Task::query()->with('users')->findOrFail(10), $teamLead, Ability::Manage));
        $this->assertTrue(TaskAccess::allows(Task::query()->with('users')->findOrFail(11), $teamLead, Ability::Manage));
        $this->assertEqualsCanonicalizing([10, 11], $this->scopedIds($teamLead));
    }

    public function test_rm_via_lead_linked_task(): void
    {
        $this->enableFlags();
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);
        DB::table('leads')->insert([
            'id' => 50,
            'company_id' => 1,
            'lead_owner' => 5,
            'added_by' => 5,
            'client_name' => 'Lead 50',
        ]);
        DB::table('taskables')->insert([
            'task_id' => 1,
            'taskable_id' => 50,
            'taskable_type' => Lead::class,
        ]);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 50,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $task = Task::query()->with('users')->findOrFail(1);
        $rm = $this->mockUser(20);

        $this->assertTrue(TaskAccess::allows($task, $rm, Ability::View));
        $this->assertContains(1, $this->scopedIds($rm));
    }

    public function test_rm_via_deal_linked_task(): void
    {
        $this->enableFlags();
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);
        DB::table('leads')->insert([
            'id' => 60,
            'company_id' => 1,
            'lead_owner' => 5,
            'added_by' => 5,
            'client_name' => 'Lead 60',
        ]);
        DB::table('deals')->insert([
            'id' => 70,
            'company_id' => 1,
            'lead_id' => 60,
            'agent_id' => null,
            'added_by' => 5,
            'name' => 'Deal 70',
        ]);
        DB::table('taskables')->insert([
            'task_id' => 1,
            'taskable_id' => 70,
            'taskable_type' => Deal::class,
        ]);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 60,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $task = Task::query()->with('users')->findOrFail(1);
        $rm = $this->mockUser(20);

        $this->assertTrue(TaskAccess::allows($task, $rm, Ability::View));
        $this->assertContains(1, $this->scopedIds($rm));
    }

    public function test_role_none_denied_via_user_can_view(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['tasks_level' => 'manage']);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);

        $task = Task::query()->with('users')->findOrFail(1);
        $teammate = $this->mockUser(7);

        $this->assertFalse(TaskVisibilityService::userCanViewTask($task, $teammate, 'none', [5]));
    }

    public function test_flags_off_identical_to_legacy(): void
    {
        $this->setFeatureFlag('crm.agent-teams', false);
        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        app()->forgetInstance(RecordVisibility::class);

        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['tasks_level' => 'manage']);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1,
            'company_id' => 1,
            'lead_id' => 50,
            'user_id' => 20,
            'source' => 'manual',
            'can_see_commission' => 1,
        ]);

        $task = Task::query()->with('users')->findOrFail(1);

        $this->assertFalse(TaskAccess::allows($task, $this->mockUser(7), Ability::View));
        $this->assertFalse(TaskAccess::allows($task, $this->mockUser(20), Ability::View));
        $this->assertTrue(TaskAccess::allows($task, $this->mockUser(5), Ability::View));
    }

    public function test_scope_visible_to_user_unchanged_excludes_teammate(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7], teamLevels: ['tasks_level' => 'manage']);
        $this->seedTask(taskId: 1, assigneeIds: [5], addedBy: 5);

        $ids = Task::query()->visibleToUser(7)->pluck('id')->all();

        $this->assertNotContains(1, $ids);
        $this->assertContains(1, Task::query()->visibleToUser(5)->pluck('id')->all());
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
    private function scopedIds(User $user): array
    {
        $query = Task::query();
        TaskAccess::applyOwned($query, $user, Ability::View);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<int>  $assigneeIds
     */
    private function seedTask(int $taskId, array $assigneeIds, int $addedBy): void
    {
        foreach (array_unique(array_merge($assigneeIds, [$addedBy])) as $userId) {
            if (! DB::table('users')->where('id', $userId)->exists()) {
                DB::table('users')->insert([
                    'id' => $userId,
                    'company_id' => 1,
                    'name' => "User {$userId}",
                    'status' => 'active',
                ]);
            }
        }

        DB::table('tasks')->insert([
            'id' => $taskId,
            'company_id' => 1,
            'added_by' => $addedBy,
            'created_by' => $addedBy,
            'heading' => "Task {$taskId}",
        ]);

        foreach ($assigneeIds as $userId) {
            DB::table('task_users')->insert([
                'task_id' => $taskId,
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
