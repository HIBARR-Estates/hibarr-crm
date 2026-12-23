<?php

namespace Tests\Feature\LeadQualification;

use App\Http\Controllers\QualificationFieldMappingController;
use App\Models\Company;
use App\Models\Deal;
use App\Models\LeadQualification;
use App\Models\QualificationDealRule;
use App\Models\User;
use App\Services\PackageRoutingFieldCatalog;
use App\Services\Qualification\DealFieldCatalog;
use App\Services\Qualification\LeadFieldCatalog;
use App\Services\Qualification\QualificationDealFieldWriter;
use App\Services\Qualification\QualificationDealSaveSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsQualificationDealSchema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\LeadQualificationTestCase;

/** Saving and reading deal rules, the field catalog, and the "Saved from this call" summary. */
class QualificationDealRuleSettingsTest extends LeadQualificationTestCase
{
    use BuildsQualificationDealSchema;
    use SetsFeatureFlags;

    private User $viewer;

    private string $dealScope = 'all';

    private string $managePermission = 'all';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealSchema();
        $this->setFeatureFlag('crm.qualification-deal-mapping', true);
        Deal::unsetEventDispatcher();

        $viewer = Mockery::mock(User::class)->makePartial();
        $viewer->id = 1;
        $viewer->company_id = 1;
        $viewer->shouldReceive('permission')->andReturnUsing(fn (string $name) => $name === 'view_deals' ? $this->dealScope : $this->managePermission);
        $this->viewer = $viewer;
        session(['user' => $viewer, 'company' => Company::withoutGlobalScopes()->find(1)]);

        $this->mock(LeadFieldCatalog::class)->shouldReceive('fieldsByKey')->andReturn(['city' => ['value' => 'city', 'label' => 'City']]);
        $this->mock(PackageRoutingFieldCatalog::class)->shouldReceive('routingFieldKeysFromPayload')->andReturn([]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->dropDealSchema();
        parent::tearDown();
    }

    private function ruleData(array $overrides = []): array
    {
        return $overrides + [
            'is_active' => true, 'write_on_call_end' => true, 'write_on_deal_create' => true,
            'applies_to_all_pipelines' => false, 'pipeline_ids' => [], 'mappings' => [],
        ];
    }

    private function saveRules(?array $rules): array
    {
        $payload = ['auto_write' => true, 'mappings' => []] + ($rules === null ? [] : ['deal_rules' => $rules]);

        return app(QualificationFieldMappingController::class)->update(Request::create('/', 'PUT', $payload), 'tpl');
    }

    private function shown(): array
    {
        return app(QualificationFieldMappingController::class)->show('tpl');
    }

    public function test_the_flag_and_route_are_registered(): void
    {
        $this->assertContains('crm.qualification-deal-mapping', config('features.known_flags'));
        foreach (['deal-save', 'deal-push', 'deal-push.preview'] as $route) {
            $this->assertTrue(Route::has('lead-qualifications.'.$route));
        }
    }

    public function test_rules_save_and_reload(): void
    {
        $saved = $this->saveRules([
            $this->ruleData(['pipeline_ids' => [10, 11], 'write_on_call_end' => false, 'mappings' => [
                ['segment_key' => 'q1', 'deal_field' => 'custom_field_4', 'write_mode' => 'overwrite', 'option_map' => ['a' => 'Now', 'b' => null]],
                ['segment_key' => 'q2', 'deal_field' => null],
            ]]),
            $this->ruleData(['applies_to_all_pipelines' => true, 'pipeline_ids' => [12]]),
        ])['deal_rules'];

        $this->assertEquals($saved, $this->shown()['deal_rules']);
        $this->assertSame([10, 11], $saved[0]['pipeline_ids']);
        $this->assertFalse($saved[0]['write_on_call_end']);
        $this->assertSame([[
            'segment_key' => 'q1', 'deal_field' => 'custom_field_4', 'deal_field_label' => 'Buying window',
            'write_mode' => 'overwrite', 'option_map' => ['a' => 'Now'],
        ]], $saved[0]['mappings']);
        $this->assertSame([], $saved[1]['pipeline_ids']);
    }

    public function test_options_all_left_empty_are_not_replaced_by_their_labels(): void
    {
        $row = ['segment_key' => 'why', 'deal_field' => 'motivation'];
        $deal = $this->deal();

        $rules = $this->saveRules([$this->ruleData(['pipeline_ids' => [10], 'mappings' => [$row + ['option_map' => ['a' => null, 'b' => '']]]])])['deal_rules'];
        $this->assertSame(['a' => '', 'b' => ''], $rules[0]['mappings'][0]['option_map']);
        app(QualificationDealFieldWriter::class)->applyOnCallEnd($this->finishedCall(['why' => [['a'], ['Investment']]]));
        $this->assertNull($this->dealDetail($deal, 'motivation'));

        $this->saveRules([['mappings' => [$row + ['option_map' => []]]] + $rules[0]]);
        app(QualificationDealFieldWriter::class)->applyOnCallEnd($this->finishedCall(['why' => [['a'], ['Investment']]]));
        $this->assertSame('Investment', $this->dealDetail($deal, 'motivation'));
    }

    public function test_pipelines_can_swap_rules_and_rows_keep_their_ids(): void
    {
        [$a, $b] = $this->saveRules([$this->ruleData(['pipeline_ids' => [10]]), $this->ruleData(['pipeline_ids' => [11]])])['deal_rules'];

        $saved = $this->saveRules([['pipeline_ids' => [11]] + $a, ['pipeline_ids' => [10]] + $b])['deal_rules'];

        $this->assertSame([$a['id'], $b['id']], array_column($saved, 'id'));
        $this->assertSame([[11], [10]], array_column($saved, 'pipeline_ids'));

        $this->assertCount(1, $this->saveRules([$saved[1]])['deal_rules']);
        $this->assertSame([$b['id']], QualificationDealRule::pluck('id')->all());
    }

    public function test_a_missing_key_or_a_switched_off_flag_leaves_rules_alone(): void
    {
        $this->saveRules([$this->ruleData(['pipeline_ids' => [10]])]);

        $this->saveRules(null);
        $this->assertSame(1, QualificationDealRule::count());

        $this->setFeatureFlag('crm.qualification-deal-mapping', false);
        $this->saveRules([]);
        $this->assertSame(1, QualificationDealRule::count());
        $this->assertArrayNotHasKey('deal_rules', $this->shown());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRules')]
    public function test_invalid_rules_are_refused_and_nothing_is_saved(array $rules): void
    {
        try {
            $this->saveRules(array_map(fn (array $rule) => $this->ruleData($rule), $rules));
            $this->fail('The rules were accepted.');
        } catch (ValidationException) {
            $this->assertSame(0, QualificationDealRule::count());
        }
    }

    public static function invalidRules(): array
    {
        return [
            'pipeline in two rules' => [[['pipeline_ids' => [10]], ['pipeline_ids' => [10, 11]]]],
            'All pipelines twice' => [[['applies_to_all_pipelines' => true], ['applies_to_all_pipelines' => true]]],
            'another company\'s pipeline' => [[['pipeline_ids' => [90]]]],
            'the same rule twice' => [[['id' => 5, 'pipeline_ids' => [10]], ['id' => 5, 'pipeline_ids' => [11]]]],
            'no timing' => [[['pipeline_ids' => [10], 'write_on_call_end' => false, 'write_on_deal_create' => false]]],
            'a field that is not offered' => [[['mappings' => [['segment_key' => 'q', 'deal_field' => 'value']]]]],
        ];
    }

    public function test_another_scripts_rule_id_cannot_be_taken_over(): void
    {
        $other = $this->rule([10], ['why' => 'motivation'], template: 'other');

        $saved = $this->saveRules([$this->ruleData(['id' => $other->id, 'pipeline_ids' => [11]])])['deal_rules'];

        $this->assertNotSame($other->id, $saved[0]['id']);
        $this->assertSame(1, $other->fresh()->mappings()->count());
    }

    public function test_saving_needs_the_permission(): void
    {
        $this->managePermission = 'none';
        $this->expectException(HttpException::class);
        $this->saveRules([]);
    }

    public function test_the_catalog_lists_safe_fields_and_where_they_are_hidden(): void
    {
        DB::table('custom_fields')->where('id', 1)->update(['custom_field_category_id' => 70]);
        DB::table('custom_field_category_scopes')->insert(['company_id' => 1, 'category_id' => 71, 'pipeline_id' => 11]);

        $fields = collect(app(DealFieldCatalog::class)->fields(1))->keyBy('value');

        $this->assertSame([11], $fields['custom_field_1']['hidden_in']);
        $this->assertSame([], $fields['motivation']['hidden_in']);
        $this->assertSame(['Now', 'Later, maybe'], array_column($fields['custom_field_4']['values'], 'value'));
        $this->assertSame(['Investor'], array_column($fields['category_id']['values'], 'label'));
        foreach (['value', 'close_date', 'agent_id', 'lead_pipeline_id', 'custom_field_6'] as $absent) {
            $this->assertFalse($fields->has($absent));
        }
    }

    public function test_the_summary_shows_written_kept_and_waiting_answers(): void
    {
        $deal = $this->deal(['name' => 'Seaview']);
        DB::table('hibarr_deal_custom_fields')->insert(['deal_id' => $deal, 'message' => 'Typed']);
        $this->rule([10], ['why' => 'motivation', 'msg' => 'message'], ['write_on_deal_create' => false]);
        $this->rule([11, 12], ['why' => 'motivation'], ['write_on_call_end' => false]);
        $call = $this->finishedCall(['why' => 'Investment', 'msg' => 'Hello']);
        app(QualificationDealFieldWriter::class)->applyOnCallEnd($call);

        $summary = app(QualificationDealSaveSummary::class)->forQualification($call, $this->viewer);

        $this->assertSame('Seaview', $summary['deals'][0]['name']);
        $this->assertSame([['field' => 'motivation', 'label' => 'Motivation']], $summary['deals'][0]['written']);
        $this->assertSame([['field' => 'message', 'reason' => 'has_value', 'label' => 'Message']], $summary['deals'][0]['skipped']);
        $motivation = [['field' => 'motivation', 'label' => 'Motivation']];
        $this->assertSame([['all_pipelines' => false, 'pipelines' => ['Rental', 'Resale'], 'fields' => $motivation]], $summary['waiting']);

        // "Both" keeps filling new deals after it wrote at call end, and the summary says so.
        DB::table('qualification_deal_rules')->update(['write_on_deal_create' => true]);
        $this->assertSame([['Sales'], ['Rental', 'Resale']], array_column($this->waiting($call), 'pipelines'));
        $this->assertNotNull(app(QualificationDealFieldWriter::class)->applyOnDealCreated(Deal::findOrFail($this->deal())));

        // A newer call of the same script takes over as the one that waits.
        $this->finishedCall(['why' => 'Newer'], ['completed_at' => now()->addMinute()]);
        $this->assertSame([], $this->waiting($call));
    }

    public function test_only_answers_the_writer_would_save_are_waiting(): void
    {
        $this->rule(null, ['why' => 'motivation', 'msg' => 'message'], ['write_on_call_end' => false]);
        $call = $this->finishedCall(['why' => str_repeat('x', 256), 'msg' => 'Hello']);

        // The motivation is too long for its field.
        $this->assertSame([['message']], array_map(fn (array $group) => array_column($group['fields'], 'field'), $this->waiting($call)));
        $this->assertTrue($this->waiting($call)[0]['all_pipelines']);

        // A pipeline with a rule that is off opts out of "All pipelines".
        $this->rule([10], ['msg' => 'message'], ['is_active' => false]);
        $this->assertSame([['Rental', 'Resale']], array_column($this->waiting($call), 'pipelines'));

        // A newer call of another script takes Rental over, and only Rental.
        $this->rule([11], ['why' => 'motivation'], template: 'other');
        $newer = $this->finishedCall(['why' => 'Newer'], ['template_id' => 'other', 'completed_at' => now()->addMinute()]);
        $this->assertSame([['Resale']], array_column($this->waiting($call), 'pipelines'));
        $this->assertSame([['Rental']], array_column($this->waiting($newer), 'pipelines'));
    }

    public function test_hidden_fields_are_left_out_and_more_pipelines_do_not_reload_the_answers(): void
    {
        DB::table('pipeline_field_scopes')->insert([
            'company_id' => 1, 'model' => Deal::CUSTOM_FIELD_MODEL, 'pipeline_id' => 11, 'scopeable_type' => 'hibarr_field', 'scopeable_key' => 'message',
        ]);
        $this->rule(null, ['why' => 'motivation', 'msg' => 'message'], ['write_on_call_end' => false]);
        $call = $this->finishedCall(['why' => 'Investment', 'msg' => 'Hello']);

        DB::enableQueryLog();
        $waiting = $this->waiting($call);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([['Sales', 'Resale'], ['Rental']], array_column($waiting, 'pipelines'));
        $this->assertSame(['message'], array_column($waiting[1]['fields'], 'field'));
        $this->assertCount(1, array_filter($queries, fn (string $sql) => str_contains($sql, 'from "lead_qualification_answers"')));
    }

    private function waiting(LeadQualification $call): array
    {
        return app(QualificationDealSaveSummary::class)->forQualification($call, $this->viewer)['waiting'] ?? [];
    }

    public function test_the_summary_does_not_name_a_deal_the_viewer_cannot_open(): void
    {
        $this->deal(['name' => 'Secret', 'added_by' => 9]);
        $this->rule([10], ['why' => 'motivation']);
        $call = $this->finishedCall(['why' => 'Investment']);
        app(QualificationDealFieldWriter::class)->applyOnCallEnd($call);
        $this->dealScope = 'none';

        $summary = app(QualificationDealSaveSummary::class)->forQualification($call, $this->viewer);

        $this->assertStringNotContainsString('Secret', json_encode($summary));
        $this->assertNull($summary['deals'][0]['url']);
        $this->assertSame([], $summary['deals'][0]['written']);
    }
}
