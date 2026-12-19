<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DealAutomationLog extends BaseModel
{
    use HasCompany, HasFactory;

    protected $table = 'deal_automation_logs';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const CHANNELS = ['stage', 'field', 'lock', 'email', 'task', 'note', 'meta', 'wait', 'owner'];

    protected $fillable = [
        'company_id',
        'deal_id',
        'lead_id',
        'automation_id',
        'run_id',
        'action',
        'status',
        'channel',
        'details',
        'executed_at',
    ];

    protected $casts = [
        'details' => 'array',
        'executed_at' => 'datetime',
    ];

    /**
     * Executions per automation: one run is every step sharing a run_id, so a three-action
     * automation counts once, not three times. Keyed by automation id as
     * {runs, last_run_at}; an automation that never ran has no entry.
     *
     * @return \Illuminate\Support\Collection<int, static>
     */
    public static function runStats(?int $automationId = null): \Illuminate\Support\Collection
    {
        return static::query()
            ->whereNotNull('automation_id')
            ->when($automationId !== null, fn ($q) => $q->where('automation_id', $automationId))
            ->selectRaw('automation_id, COUNT(DISTINCT run_id) as runs, MAX(executed_at) as last_run_at')
            ->groupBy('automation_id')
            ->get()
            ->keyBy('automation_id');
    }

    // ── Relationships ────────────────────────────────────────────

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(DealAutomation::class, 'automation_id');
    }
}
