<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one qualification call wrote to one deal. Unique per call and deal.
 */
class QualificationDealWrite extends BaseModel
{
    public const TRIGGER_CALL_END = 'call_end';

    public const TRIGGER_DEAL_CREATED = 'deal_created';

    /** An agent saved the call to the deal by hand. */
    public const TRIGGER_MANUAL = 'manual';

    protected $fillable = [
        'lead_qualification_id',
        'deal_id',
        'rule_id',
        'trigger',
        'written_fields',
        'skipped_fields',
    ];

    protected $casts = [
        'written_fields' => 'array',
        'skipped_fields' => 'array',
    ];

    public function qualification(): BelongsTo
    {
        return $this->belongsTo(LeadQualification::class, 'lead_qualification_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }
}
