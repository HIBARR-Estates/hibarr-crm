<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One script question -> one deal field, inside a deal rule. Write modes are QualificationFieldMapping's.
 */
class QualificationDealFieldMapping extends BaseModel
{
    protected $fillable = [
        'rule_id',
        'segment_key',
        'deal_field',
        'write_mode',
        'option_map',
    ];

    protected $casts = [
        'option_map' => 'array',
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(QualificationDealRule::class, 'rule_id');
    }
}
