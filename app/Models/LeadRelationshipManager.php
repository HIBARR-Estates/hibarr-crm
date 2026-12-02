<?php

namespace App\Models;

use App\Scopes\ActiveScope;
use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeadRelationshipManager extends BaseModel
{
    use HasCompany;

    protected $table = 'lead_relationship_managers';

    protected $guarded = ['id'];

    protected $casts = [
        'can_see_commission' => 'boolean',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScope(ActiveScope::class);
    }

    public function assignedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withoutGlobalScope(ActiveScope::class);
    }
}
