<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Where (pipelines) and when (call end / deal created) a script's answers are written to deals.
 */
class QualificationDealRule extends BaseModel
{
    protected $fillable = [
        'script_setting_id',
        'is_active',
        'write_on_call_end',
        'write_on_deal_create',
        'applies_to_all_pipelines',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'write_on_call_end' => 'boolean',
        'write_on_deal_create' => 'boolean',
        'applies_to_all_pipelines' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function scriptSetting(): BelongsTo
    {
        return $this->belongsTo(QualificationScriptSetting::class, 'script_setting_id');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(QualificationDealFieldMapping::class, 'rule_id');
    }

    public function pipelines(): BelongsToMany
    {
        return $this->belongsToMany(LeadPipeline::class, 'qualification_deal_rule_pipelines', 'rule_id', 'lead_pipeline_id');
    }

    public function writesOn(string $trigger): bool
    {
        return $this->is_active && match ($trigger) {
            QualificationDealWrite::TRIGGER_CALL_END => $this->write_on_call_end,
            QualificationDealWrite::TRIGGER_DEAL_CREATED => $this->write_on_deal_create,
            // The timing is about automatic saves; only a rule that is off stops this one.
            QualificationDealWrite::TRIGGER_MANUAL => true,
            default => false,
        };
    }
}
