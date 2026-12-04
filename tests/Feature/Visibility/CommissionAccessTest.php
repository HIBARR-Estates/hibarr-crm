<?php

namespace Tests\Feature\Visibility;

use App\Models\Deal;
use App\Models\User;
use App\Services\Visibility\CommissionAccess;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/** Team lead (of the agent's team) and RMs with the toggle see commission; plain teammates and RMs without it don't. */
class CommissionAccessTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.lead-relationship-managers', true);

        foreach ([1, 2, 3, 4, 5, 6] as $id) {
            DB::table('users')->insert(['id' => $id, 'company_id' => 1, 'name' => "U{$id}", 'status' => 'active']);
        }
        DB::table('lead_agents')->insert(['id' => 1, 'company_id' => 1, 'user_id' => 2]);          // agent = user 2
        DB::table('leads')->insert(['id' => 10, 'company_id' => 1, 'lead_owner' => 2, 'added_by' => 2, 'client_name' => 'L']);
        DB::table('deals')->insert(['id' => 100, 'company_id' => 1, 'lead_id' => 10, 'agent_id' => 1, 'added_by' => 2, 'name' => 'D']);

        DB::table('agent_teams')->insert(['id' => 1, 'company_id' => 1, 'name' => 'T']);
        DB::table('agent_team_members')->insert([
            ['company_id' => 1, 'team_id' => 1, 'user_id' => 1, 'role' => 'lead'],
            ['company_id' => 1, 'team_id' => 1, 'user_id' => 2, 'role' => 'member'],
            ['company_id' => 1, 'team_id' => 1, 'user_id' => 3, 'role' => 'member'],
        ]);
        DB::table('lead_relationship_managers')->insert([
            ['company_id' => 1, 'lead_id' => 10, 'user_id' => 4, 'source' => 'manual', 'can_see_commission' => 1],
            ['company_id' => 1, 'lead_id' => 10, 'user_id' => 5, 'source' => 'automation', 'can_see_commission' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    private function user(int $id): User
    {
        $u = new User();
        $u->id = $id;

        return $u;
    }

    public function test_team_lead_of_the_agents_team_sees_commission(): void
    {
        $this->assertTrue(CommissionAccess::grantsCommissionView($this->user(1), Deal::find(100)));
    }

    public function test_plain_teammate_does_not(): void
    {
        $this->assertFalse(CommissionAccess::grantsCommissionView($this->user(3), Deal::find(100)));
    }

    public function test_rm_sees_it_only_with_the_toggle(): void
    {
        $this->assertTrue(CommissionAccess::grantsCommissionView($this->user(4), Deal::find(100)));
        $this->assertFalse(CommissionAccess::grantsCommissionView($this->user(5), Deal::find(100)));
    }

    public function test_outsider_and_flags_off(): void
    {
        $this->assertFalse(CommissionAccess::grantsCommissionView($this->user(6), Deal::find(100)));

        $this->setFeatureFlag('crm.agent-teams', false);
        $this->setFeatureFlag('crm.lead-relationship-managers', false);
        $this->app->forgetInstance(\App\Services\Visibility\RecordVisibility::class);
        $this->assertFalse(CommissionAccess::grantsCommissionView($this->user(1), Deal::find(100)));
        $this->assertFalse(CommissionAccess::grantsCommissionView($this->user(4), Deal::find(100)));
    }
}
