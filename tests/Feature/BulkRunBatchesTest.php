<?php

namespace Tests\Feature;

use App\Http\Controllers\DealController;
use App\Http\Controllers\TaskController;
use App\Models\Company;
use App\Models\User;
use App\Notifications\BulkActionCompleted;
use App\Services\BulkRunBuffer;
use App\Services\DealNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/** Task and deal bulk actions over 200 records, sent the way useBulkRunner sends them. */
class BulkRunBatchesTest extends TestCase
{
    use BuildsVisibilitySchema;
    use SetsFeatureFlags;

    private User $actor;

    /** @var array<string, string> */
    private array $permissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildVisibilitySchema();
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('priority')->nullable();
            $table->unsignedInteger('project_id')->nullable();
            $table->timestamps();
        });
        Schema::table('users', fn (Blueprint $table) => $table->string('image')->nullable());
        Schema::table('deals', fn (Blueprint $table) => $table->boolean('is_locked')->default(false));
        Schema::create('projects', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('project_admin')->nullable();
            $table->softDeletes();
        });
        Schema::create('custom_fields_data', function (Blueprint $table) {
            $table->increments('id');
            $table->string('model');
            $table->unsignedInteger('model_id');
        });
        Notification::fake();

        DB::table('users')->insert(['id' => 1, 'company_id' => 1, 'name' => 'U1', 'status' => 'active']);
        foreach (array_chunk(range(1, 450), 100) as $ids) {
            DB::table('tasks')->insert(array_map(fn ($id) => ['id' => $id, 'company_id' => 1, 'added_by' => 1, 'heading' => "T{$id}", 'priority' => 'low'], $ids));
            DB::table('deals')->insert(array_map(fn ($id) => ['id' => $id, 'company_id' => 1, 'name' => "D{$id}", 'is_locked' => $id === 7], $ids));
        }

        $this->actor = Mockery::mock(User::class)->makePartial();
        $this->actor->id = 1;
        $this->actor->shouldReceive('permission')->andReturnUsing(fn ($name) => $this->permissions[$name] ?? 'all');
        session(['user' => $this->actor, 'user_roles' => ['admin'], 'company' => Company::find(1)]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Schema::dropIfExists('projects');
        Schema::dropIfExists('custom_fields_data');
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_a_task_run_reaches_every_task_and_sends_one_email(): void
    {
        $action = ['action_type' => 'bulk_update', 'fields' => ['priority'], 'priority' => 'high'];

        $this->runInBatches(TaskController::class, $action, range(1, 450));

        $this->assertSame(450, DB::table('tasks')->where('priority', 'high')->count());
        $this->assertOneEmailFor(450);
    }

    public function test_task_reassignment_reaches_every_task(): void
    {
        $this->runInBatches(TaskController::class, ['action_type' => 'change-assignee', 'user_id' => [1]], range(1, 450));

        $this->assertSame(450, DB::table('task_users')->where('user_id', 1)->distinct()->count('task_id'));
    }

    public function test_a_stopped_task_run_sends_its_email_for_what_was_done(): void
    {
        $this->send(TaskController::class, ['action_type' => 'delete', 'row_ids' => '1,2,3', 'bulk_run_id' => 'r']);
        Notification::assertNothingSent();

        $this->send(TaskController::class, ['action_type' => 'finish_bulk_run', 'bulk_run_id' => 'r']);
        $this->send(TaskController::class, ['action_type' => 'finish_bulk_run', 'bulk_run_id' => 'r']);

        $this->assertOneEmailFor(3);
        $this->assertTrue((fn () => $this->stopped)->call(Notification::sent($this->actor, BulkActionCompleted::class)->first()));
    }

    public function test_a_run_whose_email_failed_can_be_finished_again(): void
    {
        $buffer = app(BulkRunBuffer::class);
        $buffer->add('r', 1, fn (array $run) => [...$run, 'a']);

        try {
            $buffer->finish('r', 1, fn () => throw new \RuntimeException('queue down'));
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('queue down', $e->getMessage());
        }

        $sent = [];
        $send = function (array $run) use (&$sent) {
            $sent[] = $run;
        };
        $buffer->finish('r', 1, $send);
        $buffer->finish('r', 1, $send);

        $this->assertSame([['a']], $sent);
        $this->assertFalse($buffer->add('r', 1, fn (array $run) => $run), 'a finished run takes no more batches');
    }

    public function test_a_batch_that_cannot_be_stored_is_left_to_the_caller(): void
    {
        $lock = Mockery::mock();
        $lock->shouldReceive('block')->andReturnUsing(fn ($seconds, $callback) => $callback());
        Cache::shouldReceive('lock')->andReturn($lock);
        Cache::shouldReceive('has')->andReturn(false);
        Cache::shouldReceive('get')->andReturn([]);
        Cache::shouldReceive('put')->once()->andReturn(false);

        $this->assertFalse(app(BulkRunBuffer::class)->add('r', 1, fn () => ['a']));
    }

    public function test_a_task_run_is_refused_before_its_first_batch(): void
    {
        $this->permissions = ['delete_tasks' => 'owned', 'edit_tasks' => 'owned', 'change_status' => 'owned'];

        foreach ([['delete', []], ['change-assignee', []], ['change-status', []], ['bulk_update', ['status']], ['bulk_update', ['priority']]] as [$action, $fields]) {
            $this->assertRefused(TaskController::class, $action, $fields);
        }

        // Changing the status alone does not need edit_tasks.
        $this->permissions['change_status'] = 'all';
        $response = $this->send(TaskController::class, ['action_type' => 'resolve_ids', 'for_action' => 'bulk_update', 'for_fields' => ['status'], 'row_ids' => '1,2']);
        $this->assertSame([1, 2], $response['ids']);
    }

    public function test_an_all_matching_task_run_covers_the_filtered_tasks_only(): void
    {
        $this->setFeatureFlag('crm.tasks-workspace-redesign', true);
        // 1-300 match the priority filter; of those, 1-250 are the viewer's own.
        DB::table('tasks')->where('id', '>', 300)->update(['priority' => 'medium']);
        DB::table('task_users')->insert(array_map(fn ($id) => ['task_id' => $id, 'user_id' => 1], [...range(1, 250), ...range(400, 420)]));
        $action = ['action_type' => 'bulk_update', 'fields' => ['priority'], 'priority' => 'high'];

        // As useBulkRunner sends it: the filters on screen, and the new priority left out.
        $this->runInBatches(TaskController::class, $action, range(1, 250), [
            'select_all_matching' => true,
            'priority' => 'low',
            'quick_filter' => 'mine',
        ]);

        $this->assertSame(range(1, 250), DB::table('tasks')->where('priority', 'high')->orderBy('id')->pluck('id')->all());
        $this->assertSame(50, DB::table('tasks')->where('priority', 'low')->count());
        $this->assertSame(150, DB::table('tasks')->where('priority', 'medium')->count());
    }

    public function test_finishing_a_run_needs_access_to_the_module(): void
    {
        $this->permissions = ['view_tasks' => 'none', 'edit_deals' => 'owned', 'delete_deals' => 'none'];

        foreach ([TaskController::class, DealController::class] as $controller) {
            $this->assertForbidden($controller, ['action_type' => 'finish_bulk_run', 'bulk_run_id' => 'r']);
        }
    }

    public function test_a_deal_delete_run_skips_locked_deals_and_sends_one_email(): void
    {
        $this->mock(DealNotificationService::class)->shouldReceive('notifyDealDeleted')->times(449);

        $responses = $this->runInBatches(DealController::class, ['action_type' => 'delete'], range(1, 450));

        $this->assertSame([7], DB::table('deals')->pluck('id')->all());
        $this->assertSame(449, array_sum(array_map(fn ($r) => $r['summary']['deleted'], $responses)));
        $this->assertSame(1, array_sum(array_map(fn ($r) => $r['summary']['skipped'][0]['count'], $responses)));
        $this->assertOneEmailFor(449);
    }

    public function test_a_deal_delete_run_needs_the_delete_permission(): void
    {
        $this->permissions = ['delete_deals' => 'owned'];

        $this->assertRefused(DealController::class, 'delete');
    }

    /** @param  array<string, mixed>|null  $target  what is selected, when not the ids themselves */
    private function runInBatches(string $controller, array $action, array $ids, ?array $target = null): array
    {
        $resolved = $this->send($controller, [
            'action_type' => 'resolve_ids',
            'for_action' => $action['action_type'],
            'for_fields' => $action['fields'] ?? null,
        ] + ($target ?? ['row_ids' => implode(',', $ids)]));
        $this->assertSame($ids, $resolved['ids']);

        $batches = array_chunk($resolved['ids'], 50);
        $responses = [];
        foreach ($batches as $i => $batch) {
            $responses[] = $response = $this->send($controller, $action + [
                'row_ids' => implode(',', $batch),
                'bulk_run_id' => 'run',
                'bulk_run_final' => $i === count($batches) - 1,
            ]);
            $this->assertSame('success', $response['status']);
        }

        return $responses;
    }

    private function send(string $controller, array $data): array
    {
        $request = Request::create('/apply-quick-action', 'POST', $data, server: ['HTTP_ACCEPT' => 'application/json']);
        $this->app->instance('request', $request);

        return app($controller)->applyQuickAction($request);
    }

    private function assertRefused(string $controller, string $action, array $fields = []): void
    {
        $this->assertForbidden($controller, ['action_type' => 'resolve_ids', 'for_action' => $action, 'for_fields' => $fields, 'row_ids' => '1,2']);
    }

    private function assertForbidden(string $controller, array $data): void
    {
        try {
            $this->send($controller, $data);
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());

            return;
        }
        $this->fail("Expected a 403 from {$controller} for {$data['action_type']}.");
    }

    private function assertOneEmailFor(int $count): void
    {
        $sent = Notification::sent($this->actor, BulkActionCompleted::class);
        $this->assertCount(1, $sent);
        $this->assertSame($count, (fn () => $this->count)->call($sent->first()));
    }
}
