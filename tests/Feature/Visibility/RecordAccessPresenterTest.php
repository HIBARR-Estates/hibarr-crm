<?php

namespace Tests\Feature\Visibility;

use App\Models\Lead;
use App\Models\User;
use App\Services\Visibility\RecordAccessPresenter;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * The per-record access object the UI reads (crm.record-access-ui): a team View level must
 * not offer edit/delete/transfer, a Manage level and a relationship manager must offer edit,
 * delete and owner transfer stay owner-only, and nothing is produced while the flag is off.
 */
class RecordAccessPresenterTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        session(['user_roles' => ['employee']]);
        DB::table('leads')->insert(['id' => 1, 'company_id' => 1, 'lead_owner' => 5, 'added_by' => 5, 'client_name' => 'L1']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_view_level_teammate_is_read_only_and_manage_level_can_edit_but_not_delete_or_transfer(): void
    {
        $this->enable();
        $this->seedTeam(5, [7], ['leads_level' => 'view']);
        $lead = Lead::findOrFail(1);

        $view = (new RecordAccessPresenter)->forLead($lead, $this->user(7));
        $this->assertTrue($view['can_view']);
        $this->assertFalse($view['can_edit']);
        $this->assertFalse($view['can_delete']);
        $this->assertFalse($view['can_transfer']);
        $this->assertSame('team', $view['via']);
        $this->assertSame(['id' => 1, 'name' => 'Team 1', 'level' => 'view'], $view['team']);

        DB::table('agent_teams')->update(['leads_level' => 'manage']);
        $this->app->forgetInstance(RecordVisibility::class);

        $manage = (new RecordAccessPresenter)->forLead($lead, $this->user(7));
        $this->assertTrue($manage['can_edit']);
        $this->assertFalse($manage['can_delete']);
        $this->assertFalse($manage['can_transfer']);
        $this->assertSame('manage', $manage['team']['level']);
    }

    public function test_owner_can_do_everything_and_relationship_manager_can_edit_only(): void
    {
        $this->enable();
        DB::table('users')->insert(['id' => 20, 'company_id' => 1, 'name' => 'RM', 'status' => 'active']);
        DB::table('lead_relationship_managers')->insert([
            'id' => 1, 'company_id' => 1, 'lead_id' => 1, 'user_id' => 20, 'source' => 'manual', 'can_see_commission' => 1,
        ]);
        $lead = Lead::findOrFail(1);

        $owner = (new RecordAccessPresenter)->forLead($lead, $this->user(5));
        $this->assertTrue($owner['can_edit'] && $owner['can_delete'] && $owner['can_transfer']);
        $this->assertSame('owner', $owner['via']);

        $rm = (new RecordAccessPresenter)->forLead($lead, $this->user(20));
        $this->assertTrue($rm['can_edit']);
        $this->assertFalse($rm['can_delete']);
        $this->assertFalse($rm['can_transfer']);
        $this->assertSame('rm', $rm['via']);
        $this->assertNull($rm['team']);
    }

    public function test_nothing_is_produced_while_the_flag_is_off(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.record-access-ui', false);
        $this->app->forgetInstance(RecordVisibility::class);

        $this->assertNull((new RecordAccessPresenter)->forLead(Lead::findOrFail(1), $this->user(5)));
    }

    private function enable(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.lead-relationship-managers', true);
        $this->setFeatureFlag('crm.record-access-ui', true);
        $this->app->forgetInstance(RecordVisibility::class);
    }

    /** A user whose role scopes for leads are `owned` (the case team grants widen). */
    private function user(int $id): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;
        $user->setRelation('roles', collect());
        foreach (['view_lead', 'edit_lead', 'delete_lead'] as $permission) {
            $user->shouldReceive('permission')->with($permission)->andReturn('owned');
        }

        return $user;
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
    }
}
