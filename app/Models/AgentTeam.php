<?php

namespace App\Models;

use App\Enums\TeamVisibilityLevel;
use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentTeam extends BaseModel
{
    use HasCompany;

    protected $table = 'agent_teams';

    protected $guarded = ['id'];

    protected $casts = [
        'leads_level' => TeamVisibilityLevel::class,
        'deals_level' => TeamVisibilityLevel::class,
        'tasks_level' => TeamVisibilityLevel::class,
        'calls_level' => TeamVisibilityLevel::class,
        'meetings_level' => TeamVisibilityLevel::class,
    ];

    public function members(): HasMany
    {
        return $this->hasMany(AgentTeamMember::class, 'team_id');
    }
}
