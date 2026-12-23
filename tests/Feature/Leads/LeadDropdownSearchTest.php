<?php

namespace Tests\Feature\Leads;

use App\Http\Controllers\FormDataController;
use App\Models\User;
use App\Services\LeadService;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\BuildsVisibilitySchema;
use Tests\TestCase;

/**
 * The lead list behind the form-data batch (HIB-2190): a short first batch, a search that
 * reaches past it, and never a lead outside the viewer's view_lead scope.
 *
 * Viewer = user 7. Leads 1-120 belong to user 99, lead 200 to the viewer.
 */
class LeadDropdownSearchTest extends TestCase
{
    use BuildsVisibilitySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildVisibilitySchema();
        Schema::table('leads', function (Blueprint $table) {
            foreach (['client_email', 'company_name', 'country', 'mobile', 'salutation'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        session(['user_roles' => ['employee']]);
        session(['company' => \App\Models\Company::withoutGlobalScopes()->find(1)]);

        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = $this->lead($i, sprintf('Aaa %03d', $i), 99);
        }
        $rows[] = array_merge($this->lead(200, 'Zoe Zimmer', 7), [
            'client_email' => 'zz@example.test', 'company_name' => 'Nordwind', 'mobile' => '+49 176 5551234',
        ]);
        DB::table('leads')->insert($rows);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropVisibilitySchema();
        parent::tearDown();
    }

    public function test_the_first_batch_is_limited_and_search_reaches_past_it(): void
    {
        $this->actAs('all');

        $this->assertCount(100, $this->ids());
        $this->assertNotContains(200, $this->ids());

        foreach (['zimmer', 'zoe zimmer', 'zz@example', 'nordwind', '176 555'] as $term) {
            $this->assertSame([200], $this->ids($term), $term);
        }
    }

    public function test_it_lists_only_leads_the_viewer_may_see(): void
    {
        $this->actAs('owned');
        $this->assertSame([200], $this->ids());
        $this->assertSame([], $this->ids('Aaa 001'));

        $this->actAs('added');
        $this->assertSame([], $this->ids());

        $this->actAs('none');
        $this->assertSame([], $this->ids());
    }

    /** The deal forms send `paginate=false`, which must still run the permission-scoped list search. */
    public function test_the_lead_box_request_runs_the_scoped_list_search(): void
    {
        $this->actAs('owned');
        $service = Mockery::mock(LeadService::class);
        $service->shouldReceive('getPaginatedLeads')->once()
            ->withArgs(fn (Request $request) => $request->get('search') === 'zimmer' && (int) $request->get('per_page') === 30)
            ->andReturn(new \Illuminate\Pagination\LengthAwarePaginator([], 0, 30));
        $service->shouldNotReceive('getDropdownLeads');
        $this->app->instance(LeadService::class, $service);

        $request = Request::create('/account/api/form-data/leads', 'GET', [
            'search' => 'zimmer', 'per_page' => 30, 'paginate' => 'false',
        ]);

        $this->assertSame(200, app(FormDataController::class)->index($request, 'leads')->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function lead(int $id, string $name, int $owner): array
    {
        return [
            'id' => $id, 'company_id' => 1, 'client_name' => $name, 'lead_owner' => $owner, 'added_by' => 99,
            'client_email' => null, 'company_name' => null, 'mobile' => null,
        ];
    }

    /** @return list<int> */
    private function ids(?string $search = null): array
    {
        return app(LeadService::class)->getDropdownLeads(100, $search)->pluck('id')->all();
    }

    private function actAs(string $scope): void
    {
        $viewer = Mockery::mock(User::class)->makePartial();
        $viewer->forceFill(['id' => 7, 'company_id' => 1]);
        $viewer->shouldReceive('permission')->andReturn($scope);
        session(['user' => $viewer]);
        $this->app->forgetInstance(RecordVisibility::class);
    }
}
