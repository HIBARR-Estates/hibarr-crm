<?php

namespace App\Services\Qualification;

use App\Models\QualificationDealFieldMapping;
use App\Models\QualificationDealRule;
use App\Models\QualificationFieldMapping;
use App\Models\QualificationScriptSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Reads, validates and saves a script's deal rules for the field mapping settings page.
 */
class QualificationDealRuleStore
{
    public function __construct(private DealFieldCatalog $catalog) {}

    /** @return list<array<string, mixed>> */
    public function forSetting(?QualificationScriptSetting $setting, int $companyId): array
    {
        if (! $setting) {
            return [];
        }

        $labels = $this->catalog->labels($companyId);

        return $setting->dealRules()
            ->with(['mappings', 'pipelines:lead_pipelines.id'])
            ->get()
            ->map(fn (QualificationDealRule $rule) => [
                'id' => $rule->id,
                'is_active' => $rule->is_active,
                'write_on_call_end' => $rule->write_on_call_end,
                'write_on_deal_create' => $rule->write_on_deal_create,
                'applies_to_all_pipelines' => $rule->applies_to_all_pipelines,
                'pipeline_ids' => $rule->pipelines->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'mappings' => $rule->mappings
                    // A deleted custom field can neither be written nor saved again.
                    ->filter(fn (QualificationDealFieldMapping $mapping) => isset($labels[$mapping->deal_field]))
                    ->map(fn (QualificationDealFieldMapping $mapping) => [
                        'segment_key' => $mapping->segment_key,
                        'deal_field' => $mapping->deal_field,
                        'deal_field_label' => $labels[$mapping->deal_field],
                        'write_mode' => $mapping->write_mode,
                        'option_map' => $mapping->option_map ?: new \stdClass,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function validate(Request $request, int $companyId): array
    {
        $validator = Validator::make($request->only('deal_rules'), [
            'deal_rules' => ['present', 'array', 'max:100'],
            'deal_rules.*.id' => ['nullable', 'integer', 'distinct'],
            'deal_rules.*.is_active' => ['required', 'boolean'],
            'deal_rules.*.write_on_call_end' => ['required', 'boolean'],
            'deal_rules.*.write_on_deal_create' => ['required', 'boolean'],
            'deal_rules.*.applies_to_all_pipelines' => ['required', 'boolean'],
            'deal_rules.*.pipeline_ids' => ['present', 'array'],
            'deal_rules.*.pipeline_ids.*' => ['integer', Rule::exists('lead_pipelines', 'id')->where('company_id', $companyId)],
            'deal_rules.*.mappings' => ['present', 'array'],
            'deal_rules.*.mappings.*.segment_key' => ['required', 'string', 'max:191'],
            'deal_rules.*.mappings.*.deal_field' => ['nullable', 'string', Rule::in(array_keys($this->catalog->labels($companyId)))],
            'deal_rules.*.mappings.*.write_mode' => ['nullable', Rule::in(QualificationFieldMapping::WRITE_MODES)],
            'deal_rules.*.mappings.*.option_map' => ['nullable', 'array'],
            'deal_rules.*.mappings.*.option_map.*' => ['nullable', 'string', 'max:255'],
        ]);

        $validator->after(function ($validator) {
            $rules = $validator->getData()['deal_rules'] ?? null;

            if ($validator->errors()->isNotEmpty() || ! is_array($rules)) {
                return;
            }

            $specific = array_filter($rules, fn (array $rule) => ! $rule['applies_to_all_pipelines']);
            $pipelineIds = array_merge([], ...array_map(fn (array $rule) => array_unique($rule['pipeline_ids']), array_values($specific)));

            if (count($rules) - count($specific) > 1) {
                $validator->errors()->add('deal_rules', __('pages.leads.qualification_mapping.error_one_all_rule'));
            }

            if (count($pipelineIds) !== count(array_unique($pipelineIds))) {
                $validator->errors()->add('deal_rules', __('pages.leads.qualification_mapping.error_pipeline_twice'));
            }

            foreach ($rules as $index => $rule) {
                if (! $rule['write_on_call_end'] && ! $rule['write_on_deal_create']) {
                    $validator->errors()->add("deal_rules.{$index}.write_on_call_end", __('pages.leads.qualification_mapping.error_timing'));
                }
            }
        });

        return array_values($validator->validate()['deal_rules']);
    }

    /**
     * Makes the saved rules match the given list. Call inside a transaction.
     *
     * @param  list<array<string, mixed>>  $rules  as returned by validate()
     */
    public function replace(QualificationScriptSetting $setting, array $rules): void
    {
        // Two people saving the same script take turns, so "All pipelines" stays unique.
        QualificationScriptSetting::withoutGlobalScopes()->whereKey($setting->id)->lockForUpdate()->first();

        $existing = $setting->dealRules()->get()->keyBy('id');
        $kept = [];

        // Cleared first: a pipeline that moves from one rule to another would hit the unique index.
        DB::table('qualification_deal_rule_pipelines')->where('script_setting_id', $setting->id)->delete();

        foreach ($rules as $position => $data) {
            // Existing rows are updated in place so past writes keep pointing at their rule.
            $rule = $existing->pull($data['id'] ?? 0) ?? new QualificationDealRule(['script_setting_id' => $setting->id]);
            $rule->fill([
                'is_active' => $data['is_active'],
                'write_on_call_end' => $data['write_on_call_end'],
                'write_on_deal_create' => $data['write_on_deal_create'],
                'applies_to_all_pipelines' => $data['applies_to_all_pipelines'],
                'sort_order' => $position,
            ])->save();
            $kept[] = $rule->id;

            if (! $rule->applies_to_all_pipelines) {
                DB::table('qualification_deal_rule_pipelines')->insert(array_map(fn ($pipelineId) => [
                    'rule_id' => $rule->id,
                    'script_setting_id' => $setting->id,
                    'lead_pipeline_id' => (int) $pipelineId,
                ], array_values(array_unique($data['pipeline_ids']))));
            }

            $this->replaceMappings($rule, $data['mappings']);
        }

        $setting->dealRules()->whereNotIn('id', $kept ?: [0])->get()->each->delete();
    }

    /** @param  list<array<string, mixed>>  $mappings */
    private function replaceMappings(QualificationDealRule $rule, array $mappings): void
    {
        $keptKeys = [];

        foreach ($mappings as $row) {
            if (blank($row['deal_field'] ?? null)) {
                continue;
            }

            $keptKeys[] = $row['segment_key'];
            $options = $row['option_map'] ?? [];
            $targets = array_filter($options, fn ($value) => filled($value));

            QualificationDealFieldMapping::updateOrCreate(
                ['rule_id' => $rule->id, 'segment_key' => $row['segment_key']],
                [
                    'deal_field' => $row['deal_field'],
                    'write_mode' => $row['write_mode'] ?? QualificationFieldMapping::MODE_FILL_EMPTY,
                    // No map means "use the option labels"; a map with only empty targets means "write none of them".
                    'option_map' => $targets ?: array_map(fn () => '', $options),
                ]
            );
        }

        $rule->mappings()->whereNotIn('segment_key', $keptKeys ?: [''])->delete();
    }
}
