<?php

namespace Tests\Concerns;

use App\Models\Deal;
use App\Models\LeadQualification;
use App\Models\QualificationDealRule;
use App\Models\QualificationScriptSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deal-side tables and helpers for qualification deal mapping, on top of LeadQualificationTestCase.
 *
 * Pipelines: 10 Sales, 11 Rental, 12 Resale (company 1); 90 belongs to company 2.
 * Custom fields: 1 text, 2 number, 3 date, 4 select, 5 multiselect, 6 file (not offered).
 */
trait BuildsQualificationDealSchema
{
    protected function buildDealSchema(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('date_format')->default('d-m-Y');
            $table->boolean('package_pipeline_routing_enabled')->default(false);
        });
        Schema::create('lead_pipelines', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->string('name');
            $table->boolean('default')->default(false);
            $table->boolean('hide_all_categories')->default(false);
        });
        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            $table->unsignedInteger('lead_pipeline_id')->nullable();
            $table->unsignedInteger('pipeline_stage_id')->nullable();
            $table->unsignedInteger('agent_id')->nullable();
            $table->unsignedInteger('category_id')->nullable();
            $table->unsignedInteger('currency_id')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->unsignedInteger('last_updated_by')->nullable();
            $table->string('name')->nullable();
            $table->string('next_follow_up')->nullable();
            $table->double('exchange_rate')->nullable();
            $table->decimal('value')->default(0);
            $table->string('outcome_status')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->boolean('commission_locked')->default(false);
            $table->dateTime('close_date')->nullable();
            $table->timestamps();
        });
        Schema::create('hibarr_deal_custom_fields', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('deal_id');
            foreach (['interested_in', 'motivation', 'purchase_timeline', 'budget_range', 'message'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('lead_category', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->string('category_name');
            $table->timestamps();
        });
        Schema::create('custom_field_groups', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->string('name')->nullable();
            $table->string('model')->nullable();
        });
        Schema::create('custom_fields', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('custom_field_group_id')->nullable();
            $table->unsignedInteger('custom_field_category_id')->nullable();
            $table->unsignedInteger('company_id')->nullable();
            $table->string('label')->nullable();
            $table->string('name')->nullable();
            $table->string('type')->nullable();
            $table->text('values')->nullable();
            $table->integer('display_order')->default(0);
        });
        Schema::create('custom_fields_data', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('custom_field_id');
            $table->unsignedInteger('model_id');
            $table->string('model')->nullable();
            $table->text('value')->nullable();
        });
        Schema::create('custom_field_category_scopes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('pipeline_id');
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->timestamps();
        });
        Schema::create('pipeline_field_scopes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
            $table->string('scopeable_type');
            $table->string('scopeable_key');
            $table->string('model');
            $table->unsignedBigInteger('pipeline_id');
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->timestamps();
        });

        // The real migration, so the tables under test are the shipped ones.
        $this->dealMappingMigration()->up();

        foreach ([[10, 1, 'Sales'], [11, 1, 'Rental'], [12, 1, 'Resale'], [90, 2, 'Other company']] as [$id, $company, $name]) {
            DB::table('lead_pipelines')->insert(['id' => $id, 'company_id' => $company, 'name' => $name]);
        }
        DB::table('lead_category')->insert(['id' => 5, 'company_id' => 1, 'category_name' => 'Investor']);
        DB::table('lead_category')->insert(['id' => 6, 'company_id' => 2, 'category_name' => 'Foreign']);
        DB::table('custom_field_groups')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Deal', 'model' => Deal::CUSTOM_FIELD_MODEL]);
        foreach ([
            [1, 'Area', 'text', null],
            [2, 'Rooms', 'number', null],
            [3, 'Viewing day', 'date', null],
            [4, 'Buying window', 'select', ['Now', 'Later, maybe']],
            [5, 'Property type', 'multiselect', ['Villa', 'Flat']],
            [6, 'Contract', 'file', null],
        ] as [$id, $label, $type, $values]) {
            DB::table('custom_fields')->insert([
                'id' => $id, 'custom_field_group_id' => 1, 'company_id' => 1, 'label' => $label, 'name' => str($label)->slug('_'),
                'type' => $type, 'values' => $values ? json_encode($values) : null,
            ]);
        }
    }

    protected function dropDealSchema(): void
    {
        $this->dealMappingMigration()->down();
        foreach (['pipeline_field_scopes', 'custom_field_category_scopes', 'custom_fields_data', 'custom_fields', 'custom_field_groups',
            'lead_category', 'hibarr_deal_custom_fields', 'deals', 'lead_pipelines'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function dealMappingMigration(): object
    {
        return require database_path('migrations/2026_12_23_100000_create_qualification_deal_mapping_tables.php');
    }

    protected function deal(array $attributes = []): int
    {
        return DB::table('deals')->insertGetId($attributes + [
            'company_id' => 1, 'lead_id' => 1, 'lead_pipeline_id' => 10, 'name' => 'Deal', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<int>|null  $pipelines  null = All pipelines
     * @param  array<string, string|array{0: string, 1?: string, 2?: array<string, string>}>  $mappings  question => field, or [field, write mode, option map]
     */
    protected function rule(?array $pipelines, array $mappings, array $attributes = [], string $template = 'tpl'): QualificationDealRule
    {
        $setting = QualificationScriptSetting::firstOrCreate(['company_id' => 1, 'template_id' => $template]);
        $rule = QualificationDealRule::create($attributes + [
            'script_setting_id' => $setting->id, 'applies_to_all_pipelines' => $pipelines === null,
        ]);
        foreach ($pipelines ?? [] as $pipelineId) {
            DB::table('qualification_deal_rule_pipelines')->insert([
                'rule_id' => $rule->id, 'script_setting_id' => $setting->id, 'lead_pipeline_id' => $pipelineId,
            ]);
        }
        foreach ($mappings as $question => $mapping) {
            $mapping = (array) $mapping;
            $rule->mappings()->create([
                'segment_key' => $question, 'deal_field' => $mapping[0], 'write_mode' => $mapping[1] ?? 'fill_empty', 'option_map' => $mapping[2] ?? [],
            ]);
        }

        return $rule;
    }

    /** @param  array<string, string|array{0: list<string>, 1: list<string>, 2?: string}>  $answers  question => text, or [option keys, labels, note] */
    protected function finishedCall(array $answers, array $attributes = []): LeadQualification
    {
        $qualification = LeadQualification::create($attributes + [
            'company_id' => 1, 'lead_id' => 1, 'template_id' => 'tpl', 'template_version' => 1, 'agent_id' => 1,
            'status' => 'completed', 'started_at' => now(), 'completed_at' => now(),
        ]);
        foreach ($answers as $question => $answer) {
            $qualification->answers()->create([
                'segment_key' => $question,
                'answer_values' => is_array($answer) ? $answer[0] : [],
                'answer_labels' => is_array($answer) ? $answer[1] : null,
                'answer_text' => is_array($answer) ? ($answer[2] ?? null) : $answer,
            ]);
        }

        return $qualification;
    }

    protected function dealDetail(int $dealId, string $column): ?string
    {
        return DB::table('hibarr_deal_custom_fields')->where('deal_id', $dealId)->value($column);
    }

    protected function dealCustomValue(int $dealId, int $fieldId): ?string
    {
        return DB::table('custom_fields_data')->where(['model_id' => $dealId, 'custom_field_id' => $fieldId, 'model' => Deal::CUSTOM_FIELD_MODEL])->value('value');
    }
}
