<?php

namespace App\Models;

use App\Enums\TeamVisibilityLevel;
use App\Scopes\ActiveScope;
use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentTeamMember extends BaseModel
{
    use HasCompany;

    protected $table = 'agent_team_members';

    protected $guarded = ['id'];

    protected $casts = [
        'notify_team_events' => 'boolean',
        'leads_level' => TeamVisibilityLevel::class,
        'deals_level' => TeamVisibilityLevel::class,
        'tasks_level' => TeamVisibilityLevel::class,
        'calls_level' => TeamVisibilityLevel::class,
        'meetings_level' => TeamVisibilityLevel::class,
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(AgentTeam::class, 'team_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScope(ActiveScope::class);
    }
}
