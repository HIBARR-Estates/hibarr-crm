<?php

namespace Tests\Feature\LeadQualification;

use App\Models\Deal;
use App\Models\QualificationDealWrite;
use App\Services\CrmEventService;
use App\Services\DealCreationService;
use App\Services\LeadAutomationService;
use App\Services\LeadQualificationService;
use App\Services\PackagePipelineRouterService;
use App\Services\PackageRoutingFieldCatalog;
use App\Services\Qualification\QualificationDealFieldWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsQualificationDealSchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\LeadQualificationTestCase;

class QualificationDealFieldWriterTest extends LeadQualificationTestCase
{
    use BuildsQualificationDealSchema;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealSchema();
        $this->actingAsSessionUser();
        $this->setFeatureFlag('crm.qualification-deal-mapping', true);
        Deal::unsetEventDispatcher();
        $this->mock(PackageRoutingFieldCatalog::class)->shouldReceive('routingFieldKeysFromPayload')->andReturn([])->byDefault();
        $this->mock(CrmEventService::class)->shouldReceive('record')->andReturnNull();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropDealSchema();
        parent::tearDown();
    }

    private function writer(): QualificationDealFieldWriter
    {
        return app(QualificationDealFieldWriter::class);
    }

    private function created(int $dealId): ?QualificationDealWrite
    {
        return $this->writer()->applyOnDealCreated(Deal::findOrFail($dealId));
    }

    public function test_call_end_updates_every_open_unlocked_deal_a_rule_covers(): void
    {
        $older = $this->deal(['created_at' => now()->subDays(3)]);
        $newest = $this->deal(['created_at' => now()->subDays(2)]);
        $resale = $this->deal(['lead_pipeline_id' => 12, 'created_at' => now()->subDays(4)]);
        $otherPipeline = $this->deal(['lead_pipeline_id' => 11]);
        $won = $this->deal(['outcome_status' => 'won']);
        $locked = $this->deal(['is_locked' => true]);
        $otherLead = $this->deal(['lead_id' => 2]);
        $this->rule([10], ['why' => 'motivation']);
        $this->rule([12], ['why' => 'message']);

        $writes = $this->writer()->applyOnCallEnd($this->finishedCall(['why' => 'Investment']));

        $this->assertSame([$newest, $older, $resale], $writes->pluck('deal_id')->all());
        $this->assertSame([['motivation'], ['motivation'], ['message']], $writes->pluck('written_fields')->all());
        $this->assertSame('Investment', $this->dealDetail($older, 'motivation'));
        $this->assertSame('Investment', $this->dealDetail($newest, 'motivation'));
        $this->assertSame('Investment', $this->dealDetail($resale, 'message'));
        foreach ([$otherPipeline, $won, $locked, $otherLead] as $untouched) {
            $this->assertNull($this->dealDetail($untouched, 'motivation'));
        }
    }

    public function test_call_end_fills_a_field_only_in_the_pipelines_that_show_it(): void
    {
        DB::table('pipeline_field_scopes')->insert([
            'company_id' => 1, 'model' => Deal::CUSTOM_FIELD_MODEL, 'pipeline_id' => 10, 'scopeable_type' => 'hibarr_field', 'scopeable_key' => 'message',
        ]);
        $sales = $this->deal();
        $rental = $this->deal(['lead_pipeline_id' => 11]);
        $this->rule(null, ['why' => ['motivation', 'overwrite'], 'msg' => 'message']);

        $writes = $this->writer()->applyOnCallEnd($this->finishedCall(['why' => 'Investment', 'msg' => 'Hello']))->keyBy('deal_id');

        $this->assertNull($this->dealDetail($sales, 'motivation'));
        $this->assertSame('Hello', $this->dealDetail($sales, 'message'));
        $this->assertSame([['field' => 'motivation', 'reason' => 'hidden']], $writes[$sales]->skipped_fields);
        $this->assertSame('Investment', $this->dealDetail($rental, 'motivation'));
        $this->assertSame('Hello', $this->dealDetail($rental, 'message'));
    }

    public function test_one_failing_deal_does_not_stop_the_others(): void
    {
        $older = $this->deal(['created_at' => now()->subDay()]);
        $newest = $this->deal();
        $this->rule([10], ['why' => 'motivation']);
        DB::statement("CREATE TRIGGER fail_newest BEFORE INSERT ON hibarr_deal_custom_fields WHEN NEW.deal_id = {$newest} BEGIN SELECT RAISE(ABORT, 'broken'); END");

        $writes = $this->writer()->applyOnCallEnd($this->finishedCall(['why' => 'Investment']));

        $this->assertSame([$older], $writes->pluck('deal_id')->all());
        $this->assertSame('Investment', $this->dealDetail($older, 'motivation'));
        $this->assertNull($this->dealDetail($newest, 'motivation'));
    }

    public function test_deal_created_fills_from_the_latest_completed_call_only(): void
    {
        $this->rule(null, ['why' => 'motivation']);
        $this->finishedCall(['why' => 'Old'], ['completed_at' => now()->subDay()]);
        $latest = $this->finishedCall(['why' => 'Latest'], ['completed_at' => now()->subHour()]);
        $this->finishedCall(['why' => 'Abandoned'], ['status' => 'abandoned', 'completed_at' => null]);
        $this->finishedCall(['why' => 'No rule'], ['template_id' => 'other']);

        $write = $this->created($deal = $this->deal());

        $this->assertSame($latest->id, $write->lead_qualification_id);
        $this->assertSame('Latest', $this->dealDetail($deal, 'motivation'));
    }

    public function test_own_pipeline_rule_beats_all_pipelines_and_all_covers_the_rest(): void
    {
        $this->rule(null, ['why' => 'motivation']);
        $this->rule([10], ['why' => 'message']);
        $this->finishedCall(['why' => 'Investment']);

        $this->created($sales = $this->deal());
        $this->assertSame('Investment', $this->dealDetail($sales, 'message'));
        $this->assertNull($this->dealDetail($sales, 'motivation'));

        DB::table('lead_pipelines')->insert(['id' => 13, 'company_id' => 1, 'name' => 'Added later']);
        $this->created($later = $this->deal(['lead_pipeline_id' => 13]));
        $this->assertSame('Investment', $this->dealDetail($later, 'motivation'));
    }

    public function test_a_switched_off_own_rule_keeps_its_pipeline_out_of_all_pipelines(): void
    {
        $this->rule(null, ['why' => 'motivation']);
        $this->rule([10], ['why' => 'message'], ['is_active' => false]);
        $this->finishedCall(['why' => 'Investment']);

        $this->assertNull($this->created($this->deal()));
    }

    public function test_timing_decides_which_moment_writes(): void
    {
        $this->rule([10], ['why' => 'motivation'], ['write_on_deal_create' => false]);
        $this->rule([11], ['why' => 'motivation'], ['write_on_call_end' => false]);

        $call = $this->finishedCall(['why' => 'Investment']);
        $rental = $this->deal(['lead_pipeline_id' => 11]);
        $this->assertEmpty($this->writer()->applyOnCallEnd($call));
        $this->assertNotNull($this->created($rental));

        $sales = $this->deal();
        $this->assertNull($this->created($sales));
        $this->assertCount(1, $this->writer()->applyOnCallEnd($call));
    }

    public function test_nothing_is_written_without_a_pipeline_a_flag_or_a_rule(): void
    {
        $this->rule([], ['why' => 'motivation']);
        $call = $this->finishedCall(['why' => 'Investment']);
        $deal = $this->deal();
        $this->assertEmpty($this->writer()->applyOnCallEnd($call));
        $this->assertNull($this->created($deal));

        $this->rule(null, ['why' => 'motivation']);
        $this->setFeatureFlag('crm.qualification-deal-mapping', false);
        $this->assertEmpty($this->writer()->applyOnCallEnd($call));
        $this->assertNull($this->created($deal));
        $this->assertSame(0, QualificationDealWrite::count());
    }

    public function test_fill_empty_keeps_existing_values_and_overwrite_replaces_them(): void
    {
        $deal = $this->deal(['category_id' => 5]);
        DB::table('hibarr_deal_custom_fields')->insert(['deal_id' => $deal, 'motivation' => 'Typed', 'message' => 'Typed', 'budget_range' => '']);
        DB::table('custom_fields_data')->insert(['model' => Deal::CUSTOM_FIELD_MODEL, 'model_id' => $deal, 'custom_field_id' => 1, 'value' => 'Typed']);
        $this->rule([10], [
            'a' => 'motivation', 'b' => ['message', 'overwrite'], 'c' => 'budget_range', 'd' => 'category_id', 'e' => 'custom_field_1',
        ]);

        $write = $this->writer()->applyOnCallEnd($this->finishedCall(['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'Investor', 'e' => 'E']))->sole();

        $this->assertSame(['message', 'budget_range'], $write->written_fields);
        $this->assertSame(
            [['field' => 'motivation', 'reason' => 'has_value'], ['field' => 'category_id', 'reason' => 'has_value'], ['field' => 'custom_field_1', 'reason' => 'has_value']],
            $write->skipped_fields
        );
        $this->assertSame('Typed', $this->dealDetail($deal, 'motivation'));
        $this->assertSame('B', $this->dealDetail($deal, 'message'));
        $this->assertSame('Typed', $this->dealCustomValue($deal, 1));
    }

    public function test_answers_are_converted_to_the_field_type_or_skipped(): void
    {
        $deal = $this->deal();
        $this->rule([10], [
            'rooms' => 'custom_field_2', 'day' => 'custom_field_3', 'long' => 'message', 'cat' => 'category_id',
            'type' => 'custom_field_5', 'window' => ['custom_field_4', 'fill_empty', ['o1' => 'Later, maybe']], 'area' => 'custom_field_1',
        ]);

        $write = $this->writer()->applyOnCallEnd($this->finishedCall([
            'rooms' => '3', 'day' => '01.05.2027', 'long' => str_repeat('x', 256), 'cat' => 'investor',
            'type' => [['k1', 'k2'], ['villa', 'Flat']], 'window' => [['o1'], ['In a year']], 'area' => [['k9'], ['North, by the sea'], 'a side note'],
        ]))->sole();

        $this->assertSame('3', $this->dealCustomValue($deal, 2));
        $this->assertSame('2027-05-01', $this->dealCustomValue($deal, 3));
        $this->assertSame('["Villa","Flat"]', $this->dealCustomValue($deal, 5));
        $this->assertSame('Later, maybe', $this->dealCustomValue($deal, 4));
        $this->assertSame('North, by the sea', $this->dealCustomValue($deal, 1));
        $this->assertSame(5, (int) DB::table('deals')->where('id', $deal)->value('category_id'));
        $this->assertSame(
            [['field' => 'message', 'reason' => 'too_long']],
            $write->skipped_fields
        );

        DB::table('deals')->update(['outcome_status' => 'lost']);
        $this->deal();
        $write = $this->writer()->applyOnCallEnd($this->finishedCall(['day' => 'next friday']))->sole();
        $this->assertSame([['field' => 'custom_field_3', 'reason' => 'not_convertible']], $write->skipped_fields);
    }

    /** @param  array<string, mixed>  $change */
    #[\PHPUnit\Framework\Attributes\DataProvider('changesBeforeTheLock')]
    public function test_a_deal_that_changed_after_it_was_picked_is_checked_again(array $change, ?string $message): void
    {
        $deal = $this->deal();
        $this->rule([10], ['why' => 'motivation']);
        $this->rule([11], ['why' => 'message']);
        $this->rule([12], ['why' => 'motivation'], ['is_active' => false]);
        $call = $this->finishedCall(['why' => 'Investment']);
        $changed = false;
        DB::listen(function ($query) use (&$changed, $deal, $change) {
            if (! $changed && str_contains($query->sql, 'from "deals"')) {
                $changed = true;
                DB::table('deals')->where('id', $deal)->update($change);
            }
        });

        $this->writer()->applyOnCallEnd($call);

        $this->assertTrue($changed);
        $this->assertNull($this->dealDetail($deal, 'motivation'));
        $this->assertSame($message, $this->dealDetail($deal, 'message'));
    }

    public static function changesBeforeTheLock(): array
    {
        return [
            'another lead' => [['lead_id' => 2], null],
            'a pipeline that opted out' => [['lead_pipeline_id' => 12], null],
            'a pipeline with its own rule uses that rule' => [['lead_pipeline_id' => 11], 'Investment'],
            'closed' => [['outcome_status' => 'won'], null],
        ];
    }

    public function test_raw_option_keys_and_foreign_categories_are_never_written(): void
    {
        $deal = $this->deal();
        $this->rule([10], ['why' => 'motivation', 'cat' => ['category_id', 'fill_empty', ['x' => '6']]]);

        $write = $this->writer()->applyOnCallEnd($this->finishedCall(['why' => [['opt_7f3'], []], 'cat' => [['x'], ['X']]]))->sole();

        $this->assertNull($this->dealDetail($deal, 'motivation'));
        $this->assertNull(DB::table('deals')->where('id', $deal)->value('category_id'));
        $this->assertSame([], $write->written_fields);
    }

    public function test_a_field_hidden_in_the_pipeline_is_skipped_there_only(): void
    {
        $scope = ['company_id' => 1, 'model' => Deal::CUSTOM_FIELD_MODEL, 'pipeline_id' => 10];
        DB::table('pipeline_field_scopes')->insert($scope + ['scopeable_type' => 'hibarr_field', 'scopeable_key' => 'message']);
        $this->rule(null, ['why' => 'motivation', 'msg' => 'message', 'area' => 'custom_field_1']);
        $this->finishedCall(['why' => 'Investment', 'msg' => 'Hello', 'area' => 'North']);

        $write = $this->created($this->deal());
        $this->assertSame(['message'], $write->written_fields);
        $this->assertSame(['hidden', 'hidden'], array_column($write->skipped_fields, 'reason'));

        $this->assertCount(3, $this->created($this->deal(['lead_pipeline_id' => 11]))->written_fields);
    }

    public function test_a_locked_deal_is_never_written(): void
    {
        $this->rule(null, ['area' => 'custom_field_1']);
        $this->finishedCall(['area' => 'North']);

        $this->assertNull($this->created($deal = $this->deal(['is_locked' => true])));
        $this->assertNull($this->dealCustomValue($deal, 1));
    }

    public function test_repeating_the_same_call_and_deal_writes_once(): void
    {
        $deal = $this->deal();
        $this->rule(null, ['why' => ['motivation', 'overwrite']]);
        $call = $this->finishedCall(['why' => 'Investment']);

        $this->assertCount(1, $this->writer()->applyOnCallEnd($call));
        DB::table('hibarr_deal_custom_fields')->where('deal_id', $deal)->update(['motivation' => 'Edited since']);
        $this->assertEmpty($this->writer()->applyOnCallEnd($call));
        $this->assertNull($this->created($deal));
        $this->assertSame('Edited since', $this->dealDetail($deal, 'motivation'));
    }

    public function test_two_questions_on_one_field_use_the_first_answer(): void
    {
        $deal = $this->deal();
        $this->rule([10], ['a' => 'motivation', 'b' => 'motivation']);

        $write = $this->writer()->applyOnCallEnd($this->finishedCall(['a' => 'First', 'b' => 'Second']))->sole();

        $this->assertSame('First', $this->dealDetail($deal, 'motivation'));
        $this->assertSame([], $write->skipped_fields);
    }

    public function test_another_companys_deals_and_calls_are_ignored(): void
    {
        $this->rule(null, ['why' => 'motivation']);
        $this->finishedCall(['why' => 'Foreign'], ['company_id' => 2]);
        $foreign = $this->deal(['company_id' => 2, 'lead_pipeline_id' => 90]);

        $this->assertNull($this->created($this->deal()));
        $this->assertEmpty($this->writer()->applyOnCallEnd($this->finishedCall(['why' => 'Mine'], ['lead_id' => 7])));
        $this->assertNull($this->dealDetail($foreign, 'motivation'));
    }

    public function test_a_written_routing_trigger_routes_once_without_mapping_again(): void
    {
        $this->rule([10], ['cat' => 'category_id']);
        $this->rule([11], ['why' => 'motivation']);
        $this->finishedCall(['cat' => 'Investor', 'why' => 'Investment']);
        $this->mock(PackageRoutingFieldCatalog::class)->shouldReceive('routingFieldKeysFromPayload')->andReturn(['category_id']);
        $this->mock(PackagePipelineRouterService::class)->shouldReceive('attemptRoutingFromDealState')->once()
            ->andReturnUsing(fn (Deal $deal) => (bool) DB::table('deals')->where('id', $deal->id)->update(['lead_pipeline_id' => 11]));

        $this->created($deal = $this->deal());

        $this->assertNull($this->dealDetail($deal, 'motivation'));
        $this->assertSame(1, QualificationDealWrite::count());
    }

    public function test_calls_and_deals_moved_by_a_lead_merge_still_match(): void
    {
        $this->rule(null, ['why' => 'motivation']);
        $call = $this->finishedCall(['why' => 'Investment'], ['lead_id' => 2]);
        $old = $this->deal(['lead_id' => 2]);
        $this->created($old);

        // LeadMergeService moves both with query updates like these.
        DB::table('lead_qualifications')->where('lead_id', 2)->update(['lead_id' => 1]);
        DB::table('deals')->where('lead_id', 2)->update(['lead_id' => 1]);

        $this->assertNull($this->created($old));
        $this->assertSame($call->id, $this->created($this->deal())->lead_qualification_id);
    }

    public function test_a_failing_write_never_stops_the_call_from_completing(): void
    {
        $this->mock(LeadAutomationService::class)->shouldReceive('process');
        $this->deal();
        $this->rule([10], ['why' => 'motivation']);
        $call = $this->finishedCall(['why' => 'Investment'], ['status' => 'inProgress', 'completed_at' => null]);
        \Illuminate\Support\Facades\Schema::drop('hibarr_deal_custom_fields');

        $result = app(LeadQualificationService::class)->complete($call, ['outcomes' => ['callback']]);

        $this->assertSame('completed', $result['qualification']->status->value);
        $this->assertSame(0, QualificationDealWrite::count());
    }

    public function test_completing_a_call_writes_the_open_deal(): void
    {
        $this->mock(LeadAutomationService::class)->shouldReceive('process');
        $deal = $this->deal();
        $this->rule([10], ['why' => 'motivation']);
        $call = $this->finishedCall(['why' => 'Investment'], ['status' => 'inProgress', 'completed_at' => null]);

        app(LeadQualificationService::class)->complete($call, ['outcomes' => ['callback']]);

        $this->assertSame('Investment', $this->dealDetail($deal, 'motivation'));
    }

    public function test_a_deal_api_push_writes_only_the_details_it_sends(): void
    {
        $deal = $this->deal();
        DB::table('hibarr_deal_custom_fields')->insert(['deal_id' => $deal, 'motivation' => 'Investment', 'budget_range' => '100k']);
        $service = (new \ReflectionClass(DealCreationService::class))->newInstanceWithoutConstructor();
        $upsert = new \ReflectionMethod($service, 'upsertHibarrFields');

        $upsert->invoke($service, Deal::findOrFail($deal), Request::create('/', 'POST', ['customerBudget' => '200k']));

        $this->assertSame('200k', $this->dealDetail($deal, 'budget_range'));
        $this->assertSame('Investment', $this->dealDetail($deal, 'motivation'));
    }
}
