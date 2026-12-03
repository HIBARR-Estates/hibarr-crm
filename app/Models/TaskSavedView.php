<?php

namespace App\Models;

use App\Services\TaskFilters;
use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskSavedView extends BaseModel
{
    use HasCompany;

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_GLOBAL = 'global';

    /** Shared with the viewer's agent team (team_id). */
    public const VISIBILITY_TEAM = 'team';

    /**
     * Filter keys TaskController::index() reads from the request, plus the
     * redesign's own view-shape keys. A saved view is replayed straight into
     * the tasks index query string, so unknown keys must never survive.
     */
    private const ALLOWED_FILTER_KEYS = [
        'status',
        'priority',
        'assigned_to',
        'assigned_by',
        'project_id',
        'category_id',
        'labels',
        'due_date_range',
        'status_mode',
        'priority_mode',
        'category_id_mode',
        'project_id_mode',
        'assigned_to_mode',
        'assigned_by_mode',
        'labels_mode',
        'due_date_range_mode',
        'due_start_date',
        'due_end_date',
        'created_date_range',
        'created_start_date',
        'created_end_date',
        'search',
        'view',
        'group_by',
    ];

    protected $table = 'task_saved_views';

    protected $fillable = [
        'company_id',
        'user_id',
        'name',
        'filters',
        'visibility',
        'team_id',
        'pinned',
    ];

    protected $casts = [
        'filters' => 'array',
        'pinned' => 'boolean',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Views the given user may open: their own, plus anything shared with the team.
     */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        $teamId = \App\Support\SavedViewTeamScope::viewerTeamId($userId);

        return $query->where(function (Builder $q) use ($userId, $teamId) {
            $q->where('user_id', $userId)
                ->orWhere('visibility', self::VISIBILITY_GLOBAL)
                ->when($teamId !== null, fn ($w) => $w->orWhere(
                    fn ($x) => $x->where('visibility', self::VISIBILITY_TEAM)->where('team_id', $teamId)
                ));
        });
    }

    /** Only the owner may rename, re-share, or delete a view. */
    public function isEditableBy(int $userId): bool
    {
        return (int) $this->user_id === $userId;
    }

    /**
     * Keep only filter keys the tasks index actually understands.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function sanitizeFilters(array $filters): array
    {
        $allowed = array_intersect_key($filters, array_flip(self::ALLOWED_FILTER_KEYS));

        return array_filter(
            $allowed,
            fn ($value, $key) => $value !== null && $value !== '' && $value !== []
                // A mode is one of a fixed few words; anything else is not a mode.
                && (! str_ends_with((string) $key, '_mode')
                    || in_array($value, TaskFilters::modesFor(substr((string) $key, 0, -strlen('_mode'))), true)),
            ARRAY_FILTER_USE_BOTH
        );
    }
}
