<?php

namespace Tests\Feature\Deals;

use App\Http\Controllers\DealController;
use App\Http\Requests\Deal\UpdateRequest;
use App\Models\Company;
use App\Models\Deal;
use App\Models\User;
use App\Services\Deal\DealPaymentValueGuard;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\TestCase;

/**
 * Changing the lead in the deal edit form (HIB-2190), through DealController::update().
 * The update is stopped at the deal's save, which is where the lead and agent are written.
 *
 * Viewer = user 7. Deal 1 is on lead 1 (user 99's); lead 2 is the viewer's, lead 3 is user 99's.
 */
class DealUpdateLeadTest extends TestCase
{
    use BuildsVisibilitySchema;

    /** @var array<string, mixed>|null what update() was about to save */
    private ?array $saving = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        foreach (['deal_package' => 'package_id', 'lead_products' => 'product_id'] as $pivot => $column) {
            Schema::create($pivot, function (Blueprint $table) use ($column) {
                $table->unsignedInteger('deal_id');
                $table->unsignedInteger($column);
            });
        }

        foreach (['packages', 'products'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id')->nullable();
                $table->softDeletes();
            });
        }

        session(['user_roles' => ['employee'], 'company' => Company::withoutGlobalScopes()->find(1)]);

        foreach ([1 => 99, 2 => 7, 3 => 99] as $id => $owner) {
            DB::table('leads')->insert(['id' => $id, 'company_id' => 1, 'client_name' => "Lead {$id}", 'lead_owner' => $owner, 'added_by' => 99]);
        }
        DB::table('lead_agents')->insert(['id' => 40, 'company_id' => 1, 'user_id' => 99]);
        DB::table('deals')->insert(['id' => 1, 'company_id' => 1, 'lead_id' => 1, 'added_by' => 7, 'name' => 'Deal']);

        $this->mock(DealPaymentValueGuard::class)->shouldReceive('check')->andReturnNull();

        Deal::flushEventListeners();
        Deal::saving(function (Deal $deal) {
            $this->saving = $deal->only(['lead_id', 'agent_id']);
            throw new RuntimeException('reached save');
        });
    }

    protected function tearDown(): void
    {
        Deal::flushEventListeners();
        Mockery::close();
        foreach (['deal_package', 'lead_products', 'packages', 'products'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_the_picked_lead_is_saved_on_the_deal(): void
    {
        $this->update(leadId: 2);

        $this->assertSame(2, $this->saving['lead_id']);
    }

    public function test_a_lead_the_user_cannot_see_is_refused_before_anything_is_saved(): void
    {
        foreach ([3, 999] as $leadId) {
            try {
                $this->update(leadId: $leadId, agentId: 40);
                $this->fail("Lead {$leadId} was accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('lead_contact', $e->errors());
            }
        }

        $this->assertNull($this->saving);
    }

    public function test_the_current_lead_can_stay_even_when_the_user_cannot_see_it(): void
    {
        $this->update(leadId: 1);

        $this->assertSame(1, (int) $this->saving['lead_id']);
    }

    private function update(int $leadId, ?int $agentId = null): void
    {
        $viewer = Mockery::mock(User::class)->makePartial();
        $viewer->id = 7;
        $viewer->setRelation('roles', collect());
        $viewer->shouldReceive('permission')->andReturnUsing(fn (string $name) => $name === 'view_lead' ? 'owned' : 'all');
        session(['user' => $viewer]);
        $this->app->forgetInstance(RecordVisibility::class);

        $request = UpdateRequest::create('/account/deals/1', 'PUT', [
            'name' => 'Deal', 'pipeline' => 1, 'stage_id' => 1, 'lead_contact' => $leadId, 'agent_id' => $agentId,
        ]);
        $controller = app(DealController::class);
        $controller->company = (object) ['currency_id' => 1];

        try {
            $controller->update($request, 1);
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'reached save') {
                throw $e;
            }
        }
    }
}
