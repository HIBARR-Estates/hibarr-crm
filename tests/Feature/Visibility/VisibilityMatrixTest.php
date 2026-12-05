<?php

namespace Tests\Feature\Visibility;

use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;
use App\Services\Visibility\Ability;
use App\Services\Visibility\DealAccess;
use App\Services\Visibility\LeadAccess;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * Cross-entity truth table for the grant paths. Users: 1 team lead, 2 agent
 * (member), 3 other member, 4 RM, 5 outsider, 6 teammate in another company.
 * Lead 10 is owned by 2, deal 100 belongs to lead 10 with agent 2.
 */
class VisibilityMatrixTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        $this->flags(true);

        foreach ([1, 2, 3, 4, 5] as $id) {
            DB::table('users')->insert(['id' => $id, 'company_id' => 1, 'name' => "U{$id}", 'status' => 'active']);
        }
        DB::table('users')->insert(['id' => 6, 'company_id' => 2, 'name' => 'U6', 'status' => 'active']);
        DB::table('lead_agents')->insert(['id' => 1, 'company_id' => 1, 'user_id' => 2]);
        DB::table('leads')->insert(['id' => 10, 'company_id' => 1, 'lead_owner' => 2, 'added_by' => 2, 'client_name' => 'L']);
        DB::table('deals')->insert(['id' => 100, 'company_id' => 1, 'lead_id' => 10, 'agent_id' => 1, 'added_by' => 2, 'name' => 'D']);
        DB::table('agent_teams')->insert(['id' => 1, 'company_id' => 1, 'name' => 'T', 'leads_level' => 'view', 'deals_level' => 'hidden']);
        DB::table('agent_team_members')->insert([
            ['company_id' => 1, 'team_id' => 1, 'user_id' => 1, 'role' => 'lead'],
            ['company_id' => 1, 'team_id' => 1, 'user_id' => 2, 'role' => 'member'],
            ['company_id' => 1, 'team_id' => 1, 'user_id' => 3, 'role' => 'member'],
        ]);
        DB::table('lead_relationship_managers')->insert(
            ['company_id' => 1, 'lead_id' => 10, 'user_id' => 4, 'source' => 'manual', 'can_see_commission' => 1]
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    private function flags(bool $on): void
    {
        $this->setFeatureFlag('crm.agent-teams', $on);
        $this->setFeatureFlag('crm.lead-relationship-managers', $on);
        $this->app->forgetInstance(RecordVisibility::class);
    }

    private function user(int $id): User
    {
        $u = new User();
        $u->id = $id;

        return $u;
    }

    /** @return array<string, array{int, string, bool}> */
    public static function leadCases(): array
    {
        return [
            'owner views' => [2, 'view', true],
            'owner edits' => [2, 'manage', true],
            'team lead views' => [1, 'view', true],
            'team lead edits' => [1, 'manage', true],
            'member at view sees' => [3, 'view', true],
            'member at view cannot edit' => [3, 'manage', false],
            'rm views' => [4, 'view', true],
            'rm edits' => [4, 'manage', true],
            'outsider views' => [5, 'view', false],
            'other-company teammate views' => [6, 'view', false],
            'nobody deletes except owner (team lead)' => [1, 'owner', false],
            'nobody deletes except owner (rm)' => [4, 'owner', false],
            'owner deletes' => [2, 'owner', true],
        ];
    }

    /** @dataProvider leadCases */
    public function test_lead_access_matrix(int $userId, string $ability, bool $expected): void
    {
        $this->assertSame($expected, LeadAccess::allows(Lead::find(10), $this->user($userId), Ability::from($ability)));
    }

    public function test_flags_off_collapses_to_legacy_owner_only(): void
    {
        $this->flags(false);

        $this->assertTrue(LeadAccess::allows(Lead::find(10), $this->user(2), Ability::View));
        foreach ([1, 3, 4, 5] as $id) {
            $this->assertFalse(LeadAccess::allows(Lead::find(10), $this->user($id), Ability::View), "user {$id}");
        }
    }

    public function test_deal_grants_follow_the_agent_team_and_the_leads_rm(): void
    {
        // deals_level is hidden, so a plain member gets nothing; the team lead and the RM do.
        $this->assertFalse(DealAccess::allows(Deal::find(100), 3, Ability::View));
        $this->assertTrue(DealAccess::allows(Deal::find(100), 1, Ability::Manage));
        $this->assertTrue(DealAccess::allows(Deal::find(100), 4, Ability::View));
        $this->assertFalse(DealAccess::allows(Deal::find(100), 5, Ability::View));
    }

    public function test_leaving_the_team_revokes_access_immediately(): void
    {
        $this->assertTrue(LeadAccess::allows(Lead::find(10), $this->user(3), Ability::View));

        DB::table('agent_team_members')->where('user_id', 3)->delete();
        $this->app->forgetInstance(RecordVisibility::class);

        $this->assertFalse(LeadAccess::allows(Lead::find(10), $this->user(3), Ability::View));
    }
}
