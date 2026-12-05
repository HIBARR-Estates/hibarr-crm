<?php

namespace App\Services\Visibility;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class TaskAccess
{
    /** Assignee ∈ {me + teammates}  OR  task linked to a lead I'm RM of  OR  to a deal of such a lead. */
    public static function applyOwned(Builder $q, User $user, Ability $ability): void
    {
        $rv = app(RecordVisibility::class);
        $ids = array_merge([(int) $user->id], $rv->teammateIds($user, Entity::Tasks, $ability));
        $q->where(function ($w) use ($ids, $user, $ability, $rv) {
            $w->whereHas('users', fn ($u) => $u->whereIn('users.id', $ids));
            if ($ability !== Ability::Owner && $rv->rmEnabled()) {
                $managed = $rv->managedLeadIds((int) $user->id);
                $w->orWhereHas('leads', fn ($l) => $l->whereIn('leads.id', $managed))
                    ->orWhereHas('deals', fn ($d) => $d->whereIn('deals.lead_id', $managed));
            }
        });
    }

    public static function allows(Task $task, User $user, Ability $ability): bool
    {
        if ($ability === Ability::Owner) {
            return false;
        }

        $rv = app(RecordVisibility::class);
        $assigneeIds = $task->relationLoaded('users')
            ? $task->users->pluck('id')->map(fn ($id) => (int) $id)->all()
            : ($task->exists ? $task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : []);

        $allowedUserIds = array_merge([(int) $user->id], $rv->teammateIds($user, Entity::Tasks, $ability));
        if (array_intersect($assigneeIds, $allowedUserIds) !== []) {
            return true;
        }

        if (! $rv->rmEnabled() || ! $task->exists) {
            return false;
        }

        // Most viewers manage no leads: answer without touching the task's relations at all.
        $managed = $rv->managedLeadIdList((int) $user->id);
        if ($managed === []) {
            return false;
        }

        if ($task->leads()->whereIn('leads.id', $managed)->exists()) {
            return true;
        }

        return $task->deals()->whereIn('deals.lead_id', $managed)->exists();
    }

    /**
     * Whether $user may edit $task: the role scope (all / owned / added / both, project admin,
     * client of the project) or, for owned/both roles, a team / RM Manage grant. The single
     * implementation of the edit gate the task endpoints and the UI both use.
     */
    public static function canEdit(Task $task, User $user, ?string $scope = null): bool
    {
        $scope ??= (string) $user->permission('edit_tasks');
        $userId = (int) $user->id;

        if ($scope === 'all') {
            return true;
        }

        $assigneeIds = $task->relationLoaded('users')
            ? $task->users->pluck('id')->map(fn ($id) => (int) $id)->all()
            : ($task->exists ? $task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : []);
        $isAssignee = in_array($userId, $assigneeIds, true);
        $isAdder = (int) $task->added_by === $userId;
        $project = $task->project;
        $isProjectAdmin = $project !== null && (int) $project->project_admin === $userId;
        $isProjectClient = $project !== null
            && in_array('client', user_roles() ?? [], true)
            && (int) $project->client_id === $userId;

        return $isProjectAdmin
            || ($scope === 'owned' && ($isAssignee || $isProjectClient))
            || ($scope === 'added' && $isAdder)
            || ($scope === 'both' && ($isAssignee || $isAdder || $isProjectClient))
            || (in_array($scope, ['owned', 'both'], true) && self::allows($task, $user, Ability::Manage));
    }
}
