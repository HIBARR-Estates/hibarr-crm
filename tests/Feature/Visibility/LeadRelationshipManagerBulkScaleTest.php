<?php

namespace Tests\Feature\Visibility;

use App\Models\LeadRelationshipManager;
use App\Models\User;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Services\LeadRelationshipManagerService;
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

        $service->finishBulkRun('run-1', $actor);
        $service->finishBulkRun('run-1', $actor);

        Notification::assertSentToTimes(User::find(2), LeadRelationshipManagerAssigned::class, 1);
        Notification::assertSentTo(User::find(2), LeadRelationshipManagerAssigned::class, fn ($n) => $n->count === 120);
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
