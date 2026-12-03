<?php

namespace App\Services\Visibility;

use App\Models\Deal;
use App\Models\LeadAgent;

/**
 * A team lead may reassign records only to members of their own team (D15).
 * This constrains someone whose authority over the record comes from the team
 * lead role; owners, admins and people with `all` scope are not limited.
 */
final class ReassignmentGuard
{
    /**
     * Task assignees: a team lead acting only on team authority may add assignees
     * who are members of their own team (existing assignees may stay).
     *
     * @param  array<int|string>  $newUserIds
     */
    public static function taskAssigneesAllowed(\App\Models\Task $task, array $newUserIds): bool
    {
        $user = user();
        $rv = app(RecordVisibility::class);
        if ($user === null
            || ! $rv->isTeamLead($user)
            || in_array('admin', user_roles() ?? [], true)
            || $user->permission('edit_tasks') === 'all') {
            return true;
        }

        $current = $task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        // Own task, creator, or the project's admin: authority that does not come from the team role.
        $isOwnTask = in_array((int) $user->id, $current, true)
            || (int) $task->added_by === (int) $user->id
            || ($task->project && (int) $task->project->project_admin === (int) $user->id);
        if ($isOwnTask) {
            return true;
        }

        $members = $rv->teamOf((int) $user->id)['member_ids'] ?? [];
        $added = array_diff(array_map('intval', $newUserIds), $current);

        return array_diff($added, $members) === [];
    }

    /** @param  mixed  $newAgentId  A lead_agents.id (or null to unassign). */
    public static function dealAgentChangeAllowed(Deal $deal, mixed $newAgentId): bool
    {
        $user = user();
        if ($user === null) {
            return true;
        }

        $rv = app(RecordVisibility::class);
        if (! $rv->isTeamLead($user)
            || in_array('admin', user_roles() ?? [], true)
            || $user->permission('edit_deals') === 'all') {
            return true;
        }

        // The deal's own agent, a participant, or its creator (with an added/both scope) acts on their own authority.
        $createdWithOwnScope = (int) $deal->added_by === (int) $user->id
            && in_array($user->permission('edit_deals'), ['added', 'both'], true);
        $involved = $createdWithOwnScope
            || ((int) $deal->leadAgent?->user_id === (int) $user->id)
            || $deal->dealParticipants()->where('users.id', $user->id)->exists();
        if ($involved) {
            return true;
        }

        if ($newAgentId === null || $newAgentId === '') {
            return false;
        }

        $newUserId = LeadAgent::query()->whereKey((int) $newAgentId)->value('user_id');
        $team = $rv->teamOf((int) $user->id);

        return $newUserId !== null
            && $team !== null
            && in_array((int) $newUserId, $team['member_ids'], true);
    }
}
