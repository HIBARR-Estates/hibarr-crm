<?php

namespace Tests\Feature\Visibility;

use App\Http\Controllers\LeadContactController;
use App\Models\Company;
use App\Models\LeadRelationshipManager;
use App\Models\User;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Services\LeadRelationshipManagerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/** A bulk relationship-manager run reaches every lead, past the 200-lead chunk size. */
class LeadRelationshipManagerBulkScaleTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildVisibilitySchema();
        Notification::fake();
        $this->setFeatureFlag('crm.lead-relationship-managers', true);

        foreach ([1, 2, 3] as $id) {
            DB::table('users')->insert(['id' => $id, 'company_id' => 1, 'name' => "U{$id}", 'status' => 'active']);
        }
        foreach (array_chunk(range(1, 450), 100) as $ids) {
            DB::table('leads')->insert(array_map(
                fn ($id) => ['id' => $id, 'company_id' => 1, 'lead_owner' => 1, 'added_by' => 1, 'client_name' => "L{$id}"],
                $ids,
            ));
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    private function actor(): User
    {
        session(['user_roles' => ['admin']]);
        /** @var User&\Mockery\MockInterface $actor */
        $actor = Mockery::mock(User::class)->makePartial();
        $actor->id = 3;

        return $actor;
    }

    public function test_bulk_add_reaches_every_lead_without_a_lookup_per_lead(): void
    {
        $lookups = 0;
        DB::listen(function ($query) use (&$lookups) {
            $lookups += str_starts_with($query->sql, 'select') ? 1 : 0;
        });

        $result = app(LeadRelationshipManagerService::class)->bulkApply(range(1, 450), [2], 'add', $this->actor());

        $this->assertSame(450, $result['changed']);
        $this->assertSame(450, LeadRelationshipManager::where('user_id', 2)->count());
        $this->assertLessThan(20, $lookups);
        Notification::assertSentToTimes(User::find(2), LeadRelationshipManagerAssigned::class, 1);
    }

    public function test_batched_run_sends_one_digest_with_the_full_count(): void
    {
        $service = app(LeadRelationshipManagerService::class);
        $actor = $this->actor();

        foreach (array_chunk(range(1, 120), 50) as $batch) {
            $service->bulkApply($batch, [2], 'add', $actor, runId: 'run-1');
        }
        Notification::assertNothingSent();

        // The digest names the first lead, which may be gone by the time it is sent.
        DB::table('leads')->where('id', 1)->delete();
        $service->finishBulkRun('run-1', $actor);
        $service->finishBulkRun('run-1', $actor);

        Notification::assertSentToTimes(User::find(2), LeadRelationshipManagerAssigned::class, 1);
        Notification::assertSentTo(User::find(2), LeadRelationshipManagerAssigned::class, fn ($n) => $n->count === 120 && $n->leadName === 'L1');
    }

    public function test_the_last_batch_sends_the_digest_without_a_further_request(): void
    {
        $this->setFeatureFlag('crm.lead-bulk-relationship-managers', true);
        $actor = $this->actor();
        $actor->shouldReceive('permission')->andReturn('all');
        session(['user' => $actor, 'company' => Company::find(1)]);

        $send = fn (array $ids, bool $final) => app(LeadContactController::class)->applyQuickAction(
            Request::create('/lead-contact/apply-quick-action', 'POST', [
                'action_type' => 'bulk_update',
                'fields' => ['relationship_managers'],
                'relationship_manager_ids' => [2],
                'relationship_manager_mode' => 'add',
                'row_ids' => implode(',', $ids),
                'bulk_run_id' => 'run-2',
                'bulk_run_final' => $final,
            ])
        );

        $this->assertSame('success', $send(range(1, 50), false)['status']);
        Notification::assertNothingSent();

        $this->assertSame('success', $send(range(51, 70), true)['status']);
        Notification::assertSentToTimes(User::find(2), LeadRelationshipManagerAssigned::class, 1);
        Notification::assertSentTo(User::find(2), LeadRelationshipManagerAssigned::class, fn ($n) => $n->count === 70);
    }

    public function test_the_updated_count_leaves_out_leads_that_already_had_the_manager(): void
    {
        $this->setFeatureFlag('crm.lead-bulk-relationship-managers', true);
        $actor = $this->actor();
        $actor->shouldReceive('permission')->andReturn('all');
        session(['user' => $actor, 'company' => Company::find(1)]);

        $updated = fn (array $ids) => app(LeadContactController::class)->applyQuickAction(
            Request::create('/', 'POST', [
                'action_type' => 'bulk_update',
                'fields' => ['relationship_managers'],
                'relationship_manager_ids' => [2],
                'relationship_manager_mode' => 'add',
                'row_ids' => implode(',', $ids),
            ])
        )['summary']['updated'];

        $this->assertSame(10, $updated(range(1, 10)));
        $this->assertSame(5, $updated(range(6, 15)));
    }

    public function test_finish_bulk_run_sends_the_digest_of_a_run_that_stopped_early(): void
    {
        $actor = $this->actor();
        $actor->shouldReceive('permission')->andReturn('all');
        session(['user' => $actor, 'company' => Company::find(1)]);
        app(LeadRelationshipManagerService::class)->bulkApply(range(1, 50), [2], 'add', $actor, runId: 'run-3');

        $finish = fn (array $payload) => app(LeadContactController::class)->applyQuickAction(
            Request::create('/lead-contact/apply-quick-action', 'POST', ['action_type' => 'finish_bulk_run'] + $payload)
        );

        // No row_ids are sent, so this must answer before the selection is resolved.
        $this->assertSame('success', $finish([])['status']);
        Notification::assertNothingSent();

        $this->assertSame('success', $finish(['bulk_run_id' => 'run-3'])['status']);
        Notification::assertSentToTimes(User::find(2), LeadRelationshipManagerAssigned::class, 1);
        Notification::assertSentTo(User::find(2), LeadRelationshipManagerAssigned::class, fn ($n) => $n->count === 50);
    }

    public function test_a_batch_that_ends_after_the_run_was_finished_still_notifies(): void
    {
        $actor = $this->actor();
        $service = app(LeadRelationshipManagerService::class);

        $service->bulkApply(range(1, 50), [2], 'add', $actor, runId: 'run-5');
        $service->finishBulkRun('run-5', $actor);
        // The client gave up on this batch, but the server went on with it.
        $service->bulkApply(range(51, 60), [2], 'add', $actor, runId: 'run-5');

        $counts = Notification::sent(User::find(2), LeadRelationshipManagerAssigned::class)->pluck('count')->all();
        $this->assertSame([50, 10], $counts);
    }

    public function test_a_manager_deactivated_during_the_run_is_not_notified(): void
    {
        $actor = $this->actor();
        $service = app(LeadRelationshipManagerService::class);

        $service->bulkApply([1], [2], 'add', $actor, runId: 'run-6');
        DB::table('users')->where('id', 2)->update(['status' => 'deactive']);
        $service->finishBulkRun('run-6', $actor);

        Notification::assertNothingSent();
    }

    public function test_finish_bulk_run_needs_the_edit_lead_permission(): void
    {
        $actor = $this->actor();
        $actor->shouldReceive('permission')->with('edit_lead')->andReturn('none');
        session(['user' => $actor, 'company' => Company::find(1)]);
        app(LeadRelationshipManagerService::class)->bulkApply([1], [2], 'add', $actor, runId: 'run-4');

        $response = app(LeadContactController::class)->applyQuickAction(
            Request::create('/lead-contact/apply-quick-action', 'POST', ['action_type' => 'finish_bulk_run', 'bulk_run_id' => 'run-4'])
        );

        $this->assertNotSame('success', $response['status']);
        Notification::assertNothingSent();
    }

    public function test_repeating_a_partly_finished_run_only_adds_the_rest(): void
    {
        $service = app(LeadRelationshipManagerService::class);
        $service->bulkApply(range(1, 200), [2], 'add', $this->actor());

        $result = $service->bulkApply(range(1, 450), [2], 'add', $this->actor());

        $this->assertSame(250, $result['changed']);
        $this->assertSame(200, $result['skipped']['already']);
        $this->assertSame(450, LeadRelationshipManager::where('user_id', 2)->count());
    }
}
