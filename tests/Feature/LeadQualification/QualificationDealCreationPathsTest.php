<?php

namespace Tests\Feature\LeadQualification;

use App\Http\Controllers\DealController;
use App\Http\Requests\Deal\StoreRequest;
use App\Models\CommunicationActivity;
use App\Models\Company;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;
use App\Services\CommunicationActivityResolverService;
use App\Services\CrmEventService;
use App\Services\DealAgentAssignmentService;
use App\Services\DealAutomationService;
use App\Services\DealCreationService;
use App\Services\DealGatheringService;
use App\Services\DealOfferService;
use App\Services\PackagePipelineRouterService;
use App\Services\PackageRoutingFieldCatalog;
use App\Services\Reminders\DealReminderSync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\BuildsQualificationDealSchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\LeadQualificationTestCase;

/**
 * Every place that creates a deal for a lead fills it from the lead's last call, after the caller's own
 * values and the package routing.
 */
class QualificationDealCreationPathsTest extends LeadQualificationTestCase
{
    use BuildsQualificationDealSchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealSchema();
        Schema::table('deals', function (Blueprint $table) {
            $table->string('hash')->nullable();
            $table->string('value_source')->nullable();
            $table->decimal('manual_value')->nullable();
            $table->decimal('calculated_value')->nullable();
            $table->boolean('create_client')->default(false);
        });
        Schema::table('companies', fn (Blueprint $table) => $table->unsignedInteger('currency_id')->nullable());
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedInteger('client_id')->nullable();
            $table->unsignedInteger('category_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('pipeline_stages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedBigInteger('lead_pipeline_id');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->boolean('default')->default(false);
            $table->integer('priority')->default(1);
        });
        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('deal_package', function (Blueprint $table) {
            $table->unsignedBigInteger('deal_id');
            $table->unsignedBigInteger('package_id');
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
        });
        Schema::create('lead_products', function (Blueprint $table) {
            $table->unsignedBigInteger('deal_id');
            $table->unsignedBigInteger('product_id');
        });
        DB::table('lead_pipelines')->where('id', 10)->update(['default' => true]);
        foreach ([10, 11] as $pipeline) {
            DB::table('pipeline_stages')->insert(['id' => $pipeline, 'company_id' => 1, 'lead_pipeline_id' => $pipeline, 'name' => 'New', 'default' => true]);
        }

        Cache::flush();
        $this->actingAsSessionUser();
        $this->setFeatureFlag('crm.qualification-deal-mapping', true);
        // Without the observers, except that DealObserver gives a new deal its company.
        Deal::setEventDispatcher(new Dispatcher);
        Deal::creating(fn (Deal $deal) => $deal->company_id ??= 1);
        $this->mock(CrmEventService::class)->shouldReceive('record')->andReturnNull();
        $this->mock(PackageRoutingFieldCatalog::class)->shouldReceive('routingFieldKeysFromPayload')->andReturn([])->byDefault();
        $this->mock(DealAgentAssignmentService::class)->shouldReceive('resolveAgentId')->andReturnNull();
        $this->mock(DealOfferService::class)->shouldReceive('applyOffersToDeal');
        $this->mock(DealReminderSync::class)->shouldReceive('syncFromDeal');

        $this->rule([10], ['why' => 'motivation', 'area' => 'custom_field_1']);
        $this->rule([11], ['why' => 'message']);
        $this->finishedCall(['why' => 'Investment', 'area' => 'North']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        foreach (['lead_products', 'products', 'deal_package', 'packages', 'pipeline_stages'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->dropDealSchema();
        parent::tearDown();
    }

    public function test_the_deal_form_fills_the_deal_and_keeps_what_was_typed(): void
    {
        $this->storeFromForm(['custom_fields_data' => ['field_1' => 'Typed']]);

        $deal = DB::table('deals')->value('id');
        $this->assertSame('Typed', $this->dealCustomValue($deal, 1));
        $this->assertSame('Investment', $this->dealDetail($deal, 'motivation'));
    }

    public function test_the_deal_form_uses_the_rule_of_the_pipeline_it_was_routed_to(): void
    {
        $this->routeTo(11);

        $this->storeFromForm();

        $this->assertFilledByRoutedPipeline();
    }

    public function test_the_deal_api_fills_a_new_deal_before_automations_and_a_later_push_keeps_it(): void
    {
        $seenByAutomation = [];
        $this->mock(DealAutomationService::class)->shouldReceive('process')->andReturnUsing(function (Deal $deal) use (&$seenByAutomation) {
            $seenByAutomation[] = $this->dealDetail($deal->id, 'motivation');
        });
        $push = ['email' => 'jane@example.com', 'deal_name' => 'Seaview', 'pipeline_id' => 10, 'customerBudget' => '200k'];

        $deal = app(DealCreationService::class)->processDeal(1, 1, $push)['deal'];

        $this->assertSame('200k', $this->dealDetail($deal->id, 'budget_range'));
        $this->assertSame('North', $this->dealCustomValue($deal->id, 1));

        $this->finishedCall(['why' => 'Newer'], ['completed_at' => now()->addMinute()]);
        $this->assertFalse(app(DealCreationService::class)->processDeal(1, 1, $push)['is_new']);
        $this->assertSame(['Investment', 'Investment'], $seenByAutomation);
    }

    public function test_the_deal_api_uses_the_rule_of_the_pipeline_the_deal_was_routed_to(): void
    {
        $this->routeTo(11);

        app(DealCreationService::class)->processDeal(1, 1, ['email' => 'jane@example.com', 'deal_name' => 'Seaview', 'pipeline_id' => 10]);

        $this->assertFilledByRoutedPipeline();
    }

    public function test_gathering_fills_the_new_deal(): void
    {
        $deal = app(DealGatheringService::class)->initializeDeal(Lead::findOrFail(1), 10);

        $this->assertSame('Investment', $this->dealDetail($deal->id, 'motivation'));
    }

    public function test_a_communication_activity_fills_only_a_deal_it_creates(): void
    {
        $activity = Mockery::mock(CommunicationActivity::class)->makePartial();
        $activity->shouldReceive('save')->andReturnTrue();
        $activity->lead_id = 1;
        $service = app(CommunicationActivityResolverService::class);

        $deal = $service->createDealIfNeeded($activity);
        $this->assertSame('Investment', $this->dealDetail($deal->id, 'motivation'));

        DB::table('qualification_deal_writes')->delete();
        $this->assertSame($deal->id, $service->createDealIfNeeded($activity)->id);
        $this->assertDatabaseCount('qualification_deal_writes', 0);
    }

    private function storeFromForm(array $input = []): void
    {
        $user = Mockery::mock(User::withoutGlobalScopes()->find(1))->makePartial();
        $user->shouldReceive('permission')->andReturn('all');
        session(['user' => $user]);
        $controller = new class extends DealController
        {
            public function __construct() {}

            public function logSearchEntry($searchableId, $title, $route, $type, $company_id = null) {}
        };
        $controller->company = Company::withoutGlobalScopes()->find(1);

        $controller->store(StoreRequest::create('/', 'POST', $input + ['name' => 'Seaview', 'lead_contact' => 1, 'pipeline' => 10, 'stage_id' => 10]));
    }

    /** Package routing that moves the deal, as the real router would. */
    private function routeTo(int $pipelineId): void
    {
        $this->mock(PackageRoutingFieldCatalog::class)->shouldReceive('routingFieldKeysFromPayload')->andReturn(['field_1']);
        $router = $this->mock(PackagePipelineRouterService::class);
        $router->shouldReceive('normalizePackageIds')->andReturn([]);
        $router->shouldReceive('attemptRoutingFromDealState')
            ->andReturnUsing(fn (Deal $deal) => DB::table('deals')->where('id', $deal->id)->update(['lead_pipeline_id' => $pipelineId]));
    }

    private function assertFilledByRoutedPipeline(): void
    {
        $deal = DB::table('deals')->value('id');
        $this->assertSame('Investment', $this->dealDetail($deal, 'message'));
        $this->assertNull($this->dealDetail($deal, 'motivation'));
    }
}
