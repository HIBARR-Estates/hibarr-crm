<?php

namespace Tests\Feature\Visibility;

use App\Models\Deal;
use App\Models\DealNote;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\User;
use App\Services\Visibility\NoteAccess;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class NoteAccessTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        Schema::create('lead_user_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('lead_note_id');
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Schema::dropIfExists('lead_user_notes');
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_team_lead_with_owned_or_both_may_change_notes_on_a_members_lead(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7]);
        $this->insertLead(1, owner: 7);
        $note = $this->leadNote(leadId: 1, addedBy: 7);

        $this->assertTrue(NoteAccess::allowsLeadNote($note, $this->user(5), 'owned'));
        $this->assertTrue(NoteAccess::allowsLeadNote($note, $this->user(5), 'both'));
        // "added" stays the notes the user wrote.
        $this->assertFalse(NoteAccess::allowsLeadNote($note, $this->user(5), 'added'));
    }

    public function test_outsider_and_hidden_team_member_may_not_change_lead_notes(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7, 8]); // leads_level hidden
        $this->insertLead(1, owner: 7);
        $note = $this->leadNote(leadId: 1, addedBy: 7);

        $this->assertFalse(NoteAccess::allowsLeadNote($note, $this->user(99), 'both'));
        $this->assertFalse(NoteAccess::allowsLeadNote($note, $this->user(8), 'both'));
        $this->assertFalse(NoteAccess::allowsLeadNote($note, $this->user(5), 'none'));
    }

    public function test_author_and_lead_owner_may_change_lead_notes(): void
    {
        $this->enableFlags();
        $this->insertLead(1, owner: 7);
        $note = $this->leadNote(leadId: 1, addedBy: 9);

        $this->assertTrue(NoteAccess::allowsLeadNote($note, $this->user(9), 'added'));
        $this->assertTrue(NoteAccess::allowsLeadNote($note, $this->user(9), 'both'));
        $this->assertTrue(NoteAccess::allowsLeadNote($note, $this->user(7), 'owned'));
        $this->assertTrue(NoteAccess::allowsLeadNote($note, $this->user(42), 'all'));
    }

    public function test_team_lead_may_change_notes_on_a_members_deal_but_outsider_may_not(): void
    {
        $this->enableFlags();
        $this->seedTeam(leadUserId: 5, memberUserIds: [7]);
        $this->seedDeal(dealId: 1, agentUserId: 7, leadId: 10);
        $note = $this->dealNote(dealId: 1, addedBy: 7);

        $this->assertTrue(NoteAccess::allowsDealNote($note, $this->user(5), 'owned'));
        $this->assertTrue(NoteAccess::allowsDealNote($note, $this->user(5), 'both'));
        $this->assertFalse(NoteAccess::allowsDealNote($note, $this->user(5), 'added'));
        $this->assertFalse(NoteAccess::allowsDealNote($note, $this->user(99), 'both'));
    }

    private function enableFlags(): void
    {
        $this->setFeatureFlag('crm.agent-teams', true);
        $this->setFeatureFlag('crm.lead-relationship-managers', true);
        app()->forgetInstance(RecordVisibility::class);
    }

    private function user(int $id): User
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;

        return $user;
    }

    private function leadNote(int $leadId, int $addedBy): LeadNote
    {
        $note = new LeadNote;
        $note->id = 1;
        $note->lead_id = $leadId;
        $note->added_by = $addedBy;
        $note->exists = true;
        $note->setRelation('lead', Lead::query()->findOrFail($leadId));

        return $note;
    }

    private function dealNote(int $dealId, int $addedBy): DealNote
    {
        $note = new DealNote;
        $note->id = 1;
        $note->deal_id = $dealId;
        $note->added_by = $addedBy;
        $note->exists = true;
        $note->setRelation('deal', Deal::query()->findOrFail($dealId));

        return $note;
    }

    private function insertLead(int $id, int $owner): void
    {
        DB::table('leads')->insert([
            'id' => $id,
            'company_id' => 1,
            'lead_owner' => $owner,
            'added_by' => $owner,
            'client_name' => "Lead {$id}",
        ]);
    }

    private function seedDeal(int $dealId, int $agentUserId, int $leadId): void
    {
        DB::table('lead_agents')->insert(['id' => 1, 'company_id' => 1, 'user_id' => $agentUserId]);
        $this->insertLead($leadId, owner: $agentUserId);
        DB::table('deals')->insert([
            'id' => $dealId,
            'company_id' => 1,
            'lead_id' => $leadId,
            'agent_id' => 1,
            'added_by' => $agentUserId,
            'name' => "Deal {$dealId}",
        ]);
    }

    /** @param list<int> $memberUserIds */
    private function seedTeam(int $leadUserId, array $memberUserIds): void
    {
        DB::table('agent_teams')->insert([
            'id' => 1,
            'company_id' => 1,
            'name' => 'Team 1',
            'leads_level' => 'hidden',
            'deals_level' => 'hidden',
            'tasks_level' => 'hidden',
            'calls_level' => 'hidden',
            'meetings_level' => 'hidden',
        ]);

        foreach (array_values(array_unique(array_merge([$leadUserId], $memberUserIds))) as $userId) {
            DB::table('users')->insertOrIgnore([
                'id' => $userId,
                'company_id' => 1,
                'name' => "User {$userId}",
                'status' => 'active',
            ]);
            DB::table('agent_team_members')->insert([
                'company_id' => 1,
                'team_id' => 1,
                'user_id' => $userId,
                'role' => $userId === $leadUserId ? 'lead' : 'member',
            ]);
        }
    }
}
