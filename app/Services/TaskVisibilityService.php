<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use App\Services\Visibility\Ability;
use App\Services\Visibility\RecordVisibility;
use App\Services\Visibility\TaskAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

class TaskVisibilityService
{
    /**
     * Tasks visible to a user as assigner (creator) or assignee.
     */
    public static function scopeVisibleToUser(Builder|Relation $query, int $userId): Builder|Relation
    {
        return $query->visibleToUser($userId);
    }

    /**
     * The tasks a user may LIST: their own (creator/assignee) and, for roles scoped to
     * `owned`/`both`, the tasks of their agent-team teammates and of leads they are a
     * relationship manager of (same grants as TaskAccess::applyOwned). `added` roles and
     * both flags off keep exactly the personal set, so this is a no-op without grants.
     */
    public static function scopeListable(Builder|Relation $query, User $user): Builder|Relation
    {
        $rv = app(RecordVisibility::class);
        $widens = ($rv->teamsEnabled() || $rv->rmEnabled())
            && in_array($user->permission('view_tasks'), ['owned', 'both'], true);

        if (! $widens) {
            return self::scopeVisibleToUser($query, (int) $user->id);
        }

        return $query->where(function ($q) use ($user) {
            $q->visibleToUser((int) $user->id)
                ->orWhere(fn ($granted) => TaskAccess::applyOwned($granted, $user, Ability::View));
        });
    }

    /**
     * Permission scope rules for view_tasks (added / owned / both).
     */
    public static function viewPermissionRules(): array
    {
        return [
            'added' => function ($q, User $user) {
                $q->where(function ($query) use ($user) {
                    $query->where('added_by', $user->id)
                        ->orWhere('created_by', $user->id);
                });
            },
            'owned' => function ($q, User $user) {
                TaskAccess::applyOwned($q, $user, Ability::View);
            },
        ];
    }

    public static function isAssigner(Task $task, int $userId): bool
    {
        return $task->isCreatedBy($userId);
    }

    public static function userCanViewTask(Task $task, User $user, string $viewPermission, array $taskUserIds): bool
    {
        if ($viewPermission === 'all') {
            return true;
        }

        if ($viewPermission === 'none') {
            return false;
        }

        if (self::isAssigner($task, $user->id)) {
            return true;
        }

        $isAssignee = in_array($user->id, $taskUserIds, true);
        $granted = TaskAccess::allows($task, $user, Ability::View);

        return match ($viewPermission) {
            'added' => self::isAssigner($task, $user->id),
            'owned' => $isAssignee || $granted,
            'both' => $isAssignee || $granted,
            default => false,
        };
    }

    /**
     * Assignees plus assigner (creator), deduplicated.
     */
    public static function reminderRecipients(Task $task): Collection
    {
        $task->loadMissing(['users', 'createBy', 'addedByUser']);

        $recipients = $task->users;

        $assigner = $task->createBy ?? $task->addedByUser;
        if ($assigner && ! $recipients->contains('id', $assigner->id)) {
            $recipients = $recipients->push($assigner);
        }

        return $recipients->unique('id')->values();
    }

    public static function formatAssigner(Task $task): ?array
    {
        $assigner = $task->relationLoaded('createBy')
            ? $task->createBy
            : null;

        if (! $assigner && $task->relationLoaded('addedByUser')) {
            $assigner = $task->addedByUser;
        }

        if (! $assigner) {
            $assigner = $task->createBy ?? $task->addedByUser;
        }

        if (! $assigner) {
            return null;
        }

        return [
            'id' => $assigner->id,
            'name' => $assigner->name,
            'image' => $assigner->image_url ?? $assigner->image,
        ];
    }
}
