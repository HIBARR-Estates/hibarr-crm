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

        // Someone who is the deal's own agent or a participant acts on their own authority.
        $involved = ((int) $deal->leadAgent?->user_id === (int) $user->id)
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
