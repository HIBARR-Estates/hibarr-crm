<?php

namespace App\Services\Visibility;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class LeadAccess
{
    public const OWNER_RULE = 'lead_owner';

    public static function allows(Lead $lead, User $user, Ability $ability): bool
    {
        if ($lead->lead_owner !== null && (int) $lead->lead_owner === (int) $user->id) {
            return true;
        }
        if ($ability === Ability::Owner) { // delete/transfer: owner only
            return false;
        }
        $rv = app(RecordVisibility::class);
        if ($lead->lead_owner !== null
            && in_array((int) $lead->lead_owner, $rv->teammateIds($user, Entity::Leads, $ability), true)) {
            return true;
        }

        return $rv->isRelationshipManager((int) $user->id, (int) $lead->id);
    }

    /**
     * Who may change lead_owner. A relationship manager never may. Otherwise only the
     * owner, an admin, or someone whose edit_lead scope is `all` — plus one team
     * exception (D15): a team lead may move a member's lead to another member of their
     * own team. An unowned lead may be claimed by anyone who can edit it.
     */
    public static function mayTransferOwnership(Lead $lead, User $user, ?int $newOwnerId = null): bool
    {
        if ($lead->lead_owner === null) {
            return true;
        }

        // A team lead may move a member's lead to another member of their own team (D15).
        $rv = app(RecordVisibility::class);
        if ($newOwnerId !== null && $rv->isTeamLead($user)) {
            $members = $rv->teamOf((int) $user->id)['member_ids'] ?? [];
            if (in_array((int) $lead->lead_owner, $members, true) && in_array($newOwnerId, $members, true)) {
                return true;
            }
        }

        return (int) $lead->lead_owner === (int) $user->id
            || in_array('admin', user_roles() ?? [], true)
            || $user->permission('edit_lead') === 'all';
    }

    /** Adds "owner OR teammate-owned OR RM" as ONE nested where group on a leads query. */
    public static function applyOwned(Builder $q, User $user, Ability $ability, string $table = 'leads'): void
    {
        $q->where(function ($w) use ($user, $ability, $table) {
            $w->where("$table.lead_owner", $user->id);
            if ($ability === Ability::Owner) {
                return;
            }
            $rv = app(RecordVisibility::class);
            $ids = $rv->teammateIds($user, Entity::Leads, $ability);
            if ($ids !== []) {
                $w->orWhereIn("$table.lead_owner", $ids);
            }
            if ($rv->rmEnabled()) {
                $w->orWhereIn("$table.id", $rv->managedLeadIds((int) $user->id));
            }
        });
    }
}
