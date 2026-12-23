<?php

namespace Tests\Feature\LeadQualification;

use App\Http\Controllers\LeadQualificationController;
use App\Models\Company;
use App\Models\Deal;
use App\Models\LeadQualification;
use App\Models\User;
use App\Services\CrmEventService;
use App\Services\PackageRoutingFieldCatalog;
use App\Services\Qualification\QualificationDealFieldWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsQualificationDealSchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\LeadQualificationTestCase;

/** "Save to deals" on a finished call. */
class QualificationDealPushTest extends LeadQualificationTestCase
{
    use BuildsQualificationDealSchema;
    use SetsFeatureFlags;

    /** @var array<string, string> */
    private array $permissions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealSchema();
        Schema::table('leads', fn ($table) => $table->softDeletes());
        $this->setFeatureFlag('crm.qualification-deal-mapping', true);
        Deal::unsetEventDispatcher();

        $agent = Mockery::mock(User::class)->makePartial();
        $agent->id = 1;
        $agent->company_id = 1;
        $agent->shouldReceive('permission')->andReturnUsing(fn (string $name) => $this->permissions[$name] ?? 'all');
        session(['user' => $agent, 'company' => Company::withoutGlobalScopes()->find(1)]);

        $this->mock(PackageRoutingFieldCatalog::class)->shouldReceive('routingFieldKeysFromPayload')->andReturn([]);
        $this->mock(CrmEventService::class)->shouldReceive('record')->andReturnNull();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropDealSchema();
        parent::tearDown();
    }

    private function preview(LeadQualification $call): array
    {
        return app(LeadQualificationController::class)->dealPushPreview($call)['deals'];
    }

    private function push(LeadQualification $call, array $dealIds, bool $replace = false): array
    {
        return app(LeadQualificationController::class)->dealPush(
            Request::create('/', 'POST', ['deal_ids' => $dealIds, 'replace' => $replace]),
            $call
        );
    }

    public function test_the_preview_lists_open_editable_deals_and_what_would_change(): void
    {
        $sales = $this->deal(['name' => 'Seaview', 'category_id' => 5]);
        $this->deal(['name' => 'Locked', 'is_locked' => true]);
        $this->deal(['name' => 'No rule', 'lead_pipeline_id' => 11]);
        $this->deal(['name' => 'Won', 'outcome_status' => 'won']);
        $this->deal(['name' => 'Other lead', 'lead_id' => 2]);
        DB::table('hibarr_deal_custom_fields')->insert(['deal_id' => $sales, 'message' => 'Typed']);
        // The timing does not matter for a save by hand.
        $this->rule([10], [
            'why' => 'motivation', 'msg' => 'message', 'cat' => 'category_id', 'type' => 'custom_field_5', 'day' => 'custom_field_3', 'rooms' => 'custom_field_2',
        ], ['write_on_call_end' => false]);
        $call = $this->finishedCall([
            'why' => 'Investment', 'msg' => 'Hello', 'cat' => 'Investor', 'type' => [['a', 'b'], ['Villa', 'Flat']], 'day' => '01.05.2027', 'rooms' => 'many',
        ]);

        $deals = collect($this->preview($call))->keyBy('name');

        $this->assertEqualsCanonicalizing(['Seaview', 'Locked', 'No rule'], $deals->keys()->all());
        $this->assertSame(['locked', 'no_rule', null], [$deals['Locked']['blocked'], $deals['No rule']['blocked'], $deals['Seaview']['blocked']]);
        $rows = collect($deals['Seaview']['fields'])->mapWithKeys(fn (array $row) => [$row['label'] => [$row['status'], $row['value'], $row['current']]]);
        $this->assertSame(['write', 'Investment', null], $rows['Motivation']);
        $this->assertSame(['has_value', 'Hello', 'Typed'], $rows['Message']);
        $this->assertSame(['same', 'Investor', 'Investor'], $rows['Category']);
        $this->assertSame(['write', 'Villa, Flat', null], $rows['Property type']);
        $this->assertSame(['write', '01-05-2027', null], $rows['Viewing day']);
        $this->assertSame(['not_convertible', null, null], $rows['Rooms']);
        $this->assertDatabaseCount('qualification_deal_writes', 0);
    }

    public function test_an_option_with_a_comma_is_not_the_same_as_two_options(): void
    {
        $this->rule([10], ['type' => 'custom_field_5']);
        $call = $this->finishedCall(['type' => [['a', 'b'], ['Villa', 'Flat']]]);
        $stored = ['Two options' => ['Villa', 'Flat'], 'One option' => ['Villa, Flat']];

        foreach ($stored as $name => $value) {
            DB::table('custom_fields_data')->insert([
                'custom_field_id' => 5, 'model' => Deal::CUSTOM_FIELD_MODEL, 'model_id' => $this->deal(['name' => $name]), 'value' => json_encode($value),
            ]);
        }

        $statuses = collect($this->preview($call))->mapWithKeys(fn (array $deal) => [$deal['name'] => $deal['fields'][0]['status']]);

        $this->assertEquals(['Two options' => 'same', 'One option' => 'has_value'], $statuses->all());
    }

    public function test_a_call_can_be_saved_again_to_chosen_deals_only(): void
    {
        $first = $this->deal();
        $second = $this->deal();
        $this->rule(null, ['why' => 'motivation', 'msg' => 'message']);
        $call = $this->finishedCall(['why' => 'Investment', 'msg' => 'Hello']);
        app(QualificationDealFieldWriter::class)->applyOnCallEnd($call);
        DB::table('hibarr_deal_custom_fields')->update(['motivation' => 'Edited since', 'message' => '']);

        $result = $this->push($call, [$first]);

        $this->assertSame([], $result['failed_ids']);
        $this->assertSame(['Edited since', 'Hello'], [$this->dealDetail($first, 'motivation'), $this->dealDetail($first, 'message')]);
        $this->assertSame('', $this->dealDetail($second, 'message'));
        $this->assertDatabaseCount('qualification_deal_writes', 2);
        // The earlier save still counts: neither field is listed as skipped.
        $this->assertSame([[], []], array_column($result['deal_save']['deals'], 'skipped'));

        $this->push($call, [$first, $second], replace: true);

        foreach ([$first, $second] as $deal) {
            $this->assertSame(['Investment', 'Hello'], [$this->dealDetail($deal, 'motivation'), $this->dealDetail($deal, 'message')]);
        }
    }

    public function test_replace_keeps_the_first_of_two_answers_and_never_writes_hidden_fields(): void
    {
        DB::table('pipeline_field_scopes')->insert([
            'company_id' => 1, 'model' => Deal::CUSTOM_FIELD_MODEL, 'pipeline_id' => 10, 'scopeable_type' => 'hibarr_field', 'scopeable_key' => 'message',
        ]);
        $deal = $this->deal();
        $this->rule([10], ['why' => 'motivation', 'a' => 'message', 'b' => 'message']);

        $this->push($this->finishedCall(['why' => 'Investment', 'a' => 'First', 'b' => 'Second']), [$deal], replace: true);

        $this->assertNull($this->dealDetail($deal, 'motivation'));
        $this->assertSame('First', $this->dealDetail($deal, 'message'));
    }

    public function test_deals_that_may_not_be_changed_are_reported_and_the_rest_is_saved(): void
    {
        $mine = $this->deal(['added_by' => 1]);
        $refused = [
            $this->deal(['added_by' => 9]),
            $this->deal(['added_by' => 1, 'is_locked' => true]),
            $this->deal(['added_by' => 1, 'outcome_status' => 'lost']),
            $this->deal(['added_by' => 1, 'lead_id' => 2]),
            $this->deal(['added_by' => 1, 'company_id' => 2, 'lead_pipeline_id' => 90]),
            $this->deal(['added_by' => 1, 'lead_pipeline_id' => 12]),
        ];
        $this->rule(null, ['why' => 'motivation']);
        $this->rule([12], ['why' => 'motivation'], ['is_active' => false]);
        $call = $this->finishedCall(['why' => 'Investment']);
        $this->permissions['edit_deals'] = 'added';

        $result = $this->push($call, [$mine, ...$refused], replace: true);

        $this->assertSame($refused, $result['failed_ids']);
        $this->assertSame('Investment', $this->dealDetail($mine, 'motivation'));
        $this->assertSame(1, DB::table('hibarr_deal_custom_fields')->count());

        $this->permissions['edit_deals'] = 'none';
        $this->assertSame([], $this->preview($call));
        $this->assertFalse($this->canPush($call));
    }

    public function test_the_button_shows_only_when_a_deal_can_take_the_call(): void
    {
        $call = $this->finishedCall(['why' => 'Investment']);
        $this->deal(['is_locked' => true]);
        $this->rule([10], ['why' => 'motivation'], ['write_on_deal_create' => false]);
        $this->assertFalse($this->canPush($call));

        $this->deal();
        $this->assertTrue($this->canPush($call));
    }

    private function canPush(LeadQualification $call): bool
    {
        return app(LeadQualificationController::class)->dealSave($call)['deal_save']['can_push'] ?? false;
    }

    public function test_it_needs_the_flag_a_finished_call_and_access_to_the_lead(): void
    {
        $deal = $this->deal();
        $this->rule(null, ['why' => 'motivation']);
        $call = $this->finishedCall(['why' => 'Investment']);

        $this->permissions['view_lead'] = 'none';
        $this->assertRefused(ValidationException::class, fn () => $this->push($call, [$deal]));
        $this->permissions = [];
        $this->assertRefused(HttpException::class, fn () => $this->push($this->finishedCall(['why' => 'X'], ['status' => 'inProgress']), [$deal]));
        $this->setFeatureFlag('crm.qualification-deal-mapping', false);
        $this->assertRefused(HttpException::class, fn () => $this->push($call, [$deal]));

        $this->assertDatabaseCount('qualification_deal_writes', 0);
    }

    /** @param  class-string<\Throwable>  $exception */
    private function assertRefused(string $exception, callable $request): void
    {
        try {
            $request();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }
        $this->fail('The request was not refused.');
    }
}
