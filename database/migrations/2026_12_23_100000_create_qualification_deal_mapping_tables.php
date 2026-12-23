<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Qualification script answers -> deal fields, per pipeline (HIB-2191). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('qualification_deal_rules')) {
            Schema::create('qualification_deal_rules', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('script_setting_id');
                $table->boolean('is_active')->default(true);
                $table->boolean('write_on_call_end')->default(true);
                $table->boolean('write_on_deal_create')->default(true);
                // Covers every pipeline without a rule of its own; at most one per script.
                $table->boolean('applies_to_all_pipelines')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->foreign('script_setting_id', 'qual_deal_rules_setting_fk')
                    ->references('id')->on('qualification_script_settings')->cascadeOnUpdate()->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('qualification_deal_rule_pipelines')) {
            Schema::create('qualification_deal_rule_pipelines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rule_id');
                // Repeated from the rule so the database can refuse a pipeline in two rules of one script.
                $table->unsignedBigInteger('script_setting_id');
                $table->unsignedBigInteger('lead_pipeline_id');

                $table->foreign('rule_id', 'qual_deal_rule_pipes_rule_fk')
                    ->references('id')->on('qualification_deal_rules')->cascadeOnUpdate()->cascadeOnDelete();
                $table->foreign('script_setting_id', 'qual_deal_rule_pipes_setting_fk')
                    ->references('id')->on('qualification_script_settings')->cascadeOnUpdate()->cascadeOnDelete();
                $table->foreign('lead_pipeline_id', 'qual_deal_rule_pipes_pipeline_fk')
                    ->references('id')->on('lead_pipelines')->cascadeOnUpdate()->cascadeOnDelete();
                $table->unique(['script_setting_id', 'lead_pipeline_id'], 'qual_deal_rule_pipes_setting_pipeline_unique');
            });
        }

        if (! Schema::hasTable('qualification_deal_field_mappings')) {
            Schema::create('qualification_deal_field_mappings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rule_id');
                $table->string('segment_key', 191);
                // A DealFieldCatalog key: a core field name, or `custom_field_<id>`.
                $table->string('deal_field', 191);
                $table->string('write_mode', 32)->default('fill_empty');
                $table->json('option_map')->nullable();
                $table->timestamps();

                $table->foreign('rule_id', 'qual_deal_mappings_rule_fk')
                    ->references('id')->on('qualification_deal_rules')->cascadeOnUpdate()->cascadeOnDelete();
                $table->unique(['rule_id', 'segment_key'], 'qual_deal_mappings_rule_segment_unique');
            });
        }

        if (! Schema::hasTable('qualification_deal_writes')) {
            Schema::create('qualification_deal_writes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('lead_qualification_id');
                $table->unsignedBigInteger('deal_id');
                $table->unsignedBigInteger('rule_id')->nullable();
                $table->string('trigger', 32);
                $table->json('written_fields')->nullable();
                // [{ "field": "...", "reason": "has_value|hidden|not_convertible|too_long" }]
                $table->json('skipped_fields')->nullable();
                $table->timestamps();

                $table->foreign('lead_qualification_id', 'qual_deal_writes_call_fk')
                    ->references('id')->on('lead_qualifications')->cascadeOnUpdate()->cascadeOnDelete();
                $table->foreign('deal_id', 'qual_deal_writes_deal_fk')
                    ->references('id')->on('deals')->cascadeOnUpdate()->cascadeOnDelete();
                $table->foreign('rule_id', 'qual_deal_writes_rule_fk')
                    ->references('id')->on('qualification_deal_rules')->cascadeOnUpdate()->nullOnDelete();
                // One write per call and deal, so a retry can never write twice.
                $table->unique(['lead_qualification_id', 'deal_id'], 'qual_deal_writes_call_deal_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('qualification_deal_writes');
        Schema::dropIfExists('qualification_deal_field_mappings');
        Schema::dropIfExists('qualification_deal_rule_pipelines');
        Schema::dropIfExists('qualification_deal_rules');
    }
};
