<?php

namespace Tests\Feature\Visibility;

use App\Models\Lead;
use App\Models\LeadRelationshipManager;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Services\LeadRelationshipManagerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * Rules of the relationship-manager (RM) service: the owner is never an RM,
 * assignment is idempotent, inactive / foreign-company users are refused, a
 * merge unions RMs onto the kept lead, and the whole thing is inert with the
 * flag off.
 */
class LeadRelationshipManagerServiceTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    private LeadRelationshipManagerService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildVisibilitySchema();
        Notification::fake();
        $this->setFeatureFlag('crm.lead-relationship-managers', true);

        foreach ([[1, 1, 'active'], [2, 1, 'active'], [3, 1, 'active'], [4, 1, 'deactive'], [5, 2, 'active']] as [$id, $company, $status]) {
            DB::table('users')->insert(['id' => $id, 'company_id' => $company, 'name' => "U{$id}", 'status' => $status]);
        }
        DB::table('leads')->insert(['id' => 10, 'company_id' => 1, 'lead_owner' => 1, 'added_by' => 1, 'client_name' => 'A']);
        DB::table('leads')->insert(['id' => 11, 'company_id' => 1, 'lead_owner' => 2, 'added_by' => 1, 'client_name' => 'B']);

        $this->service = app(LeadRelationshipManagerService::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_assign_creates_row_and_is_idempotent(): void
    {
        $lead = Lead::find(10);

        $first = $this->service->assign($lead, 2);
        $second = $this->service->assign($lead, 2);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, LeadRelationshipManager::where('lead_id', 10)->count());
    }

    public function test_owner_cannot_be_an_rm(): void
    {
        $this->assertNull($this->service->assign(Lead::find(10), 1));
        $this->assertSame(0, LeadRelationshipManager::count());
    }

    public function test_inactive_and_other_company_users_are_refused(): void
    {
        $lead = Lead::find(10);

        $this->assertNull($this->service->assign($lead, 4));
        $this->assertNull($this->service->assign($lead, 5));
        $this->assertSame(0, LeadRelationshipManager::count());
    }

    public function test_flag_off_assigns_nothing(): void
    {
        $this->setFeatureFlag('crm.lead-relationship-managers', false);

        $this->assertNull($this->service->assign(Lead::find(10), 2));
        $this->assertSame(0, LeadRelationshipManager::count());
    }

    public function test_remove_deletes_the_row(): void
    {
        $lead = Lead::find(10);
        $this->service->assign($lead, 2);

        $this->assertTrue($this->service->remove($lead, 2));
        $this->assertFalse($this->service->remove($lead, 2));
        $this->assertSame(0, LeadRelationshipManager::count());
    }

    public function test_dedupe_owner_drops_the_new_owners_rm_row(): void
    {
        $lead = Lead::find(10);
        $this->service->assign($lead, 2);
        $this->service->assign($lead, 3);

        $this->service->dedupeOwner(10, 2);

        $this->assertSame([3], LeadRelationshipManager::where('lead_id', 10)->pluck('user_id')->all());
    }

    public function test_merge_unions_rms_onto_kept_lead_and_skips_its_owner(): void
    {
        $kept = Lead::find(10);      // owner 1
        $duplicate = Lead::find(11); // owner 2
        $this->service->assign($duplicate, 1);  // the kept lead's owner is an RM of the duplicate
        $this->service->assign($duplicate, 3);

        $this->service->mergeInto($kept, $duplicate);

        $this->assertSame([3], LeadRelationshipManager::where('lead_id', 10)->pluck('user_id')->all());
        $this->assertSame(0, LeadRelationshipManager::where('lead_id', 11)->count());
    }

    private function actor(string $manage = 'all'): \App\Models\User
    {
        session(['user_roles' => ['employee']]);
        /** @var \App\Models\User&\Mockery\MockInterface $actor */
        $actor = Mockery::mock(\App\Models\User::class)->makePartial();
        $actor->id = 3;
        $actor->shouldReceive('permission')->with('manage_lead_relationship_managers')->andReturn($manage);

        return $actor;
    }

    public function test_bulk_add_skips_owner_and_existing_and_sends_one_digest_per_rm(): void
    {
        $this->service->assign(Lead::find(11), 3, notify: false);
        Notification::fake();

        $result = $this->service->bulkApply([10, 11], [2, 3], 'add', $this->actor());

        // Lead 10: owner is 1 -> 2 and 3 added. Lead 11: owner is 2 (skipped), 3 already an RM.
        $this->assertSame(1, $result['changed']);
        $this->assertSame(1, $result['skipped']['owner']);
        $this->assertSame(1, $result['skipped']['already']);
        $this->assertSame(2, LeadRelationshipManager::where('lead_id', 10)->count());
        Notification::assertSentToTimes(\App\Models\User::find(2), LeadRelationshipManagerAssigned::class, 1);
    }

    public function test_bulk_remove_and_replace(): void
    {
        $this->service->assign(Lead::find(10), 2, notify: false);
        $this->service->assign(Lead::find(10), 3, notify: false);

        $remove = $this->service->bulkApply([10], [2, 5], 'remove', $this->actor());
        $this->assertSame(1, $remove['changed']);
        $this->assertSame([3], LeadRelationshipManager::where('lead_id', 10)->pluck('user_id')->map(fn ($i) => (int) $i)->all());

        $this->service->bulkApply([10], [2], 'replace', $this->actor());
        $this->assertSame([2], LeadRelationshipManager::where('lead_id', 10)->pluck('user_id')->map(fn ($i) => (int) $i)->all());

        $this->service->bulkApply([10], [], 'replace', $this->actor());
        $this->assertSame(0, LeadRelationshipManager::where('lead_id', 10)->count());
    }

    public function test_bulk_skips_leads_the_actor_may_not_manage(): void
    {
        $result = $this->service->bulkApply([10], [2], 'add', $this->actor('none'));

        $this->assertSame(0, $result['changed']);
        $this->assertSame(1, $result['skipped']['no_permission']);
        $this->assertSame(0, LeadRelationshipManager::count());
    }

    public function test_notify_managers_skips_the_excluded_user(): void
    {
        $lead = Lead::find(10);
        $this->service->assign($lead, 2);
        $this->service->assign($lead, 3);
        Notification::fake();

        $this->service->notifyManagers($lead, LeadRelationshipManagerAssigned::EVENT_OWNER_CHANGED, 2);

        Notification::assertSentTo(\App\Models\User::find(3), LeadRelationshipManagerAssigned::class);
        Notification::assertNotSentTo(\App\Models\User::find(2), LeadRelationshipManagerAssigned::class);
    }
}
