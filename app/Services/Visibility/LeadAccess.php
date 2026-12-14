<?php

namespace App\Services\Visibility;

use App\Models\Lead;
use App\Models\User;
use App\Support\FeatureFlags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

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

    /**
     * Referrers see the leads they referred (crm.lead-referrer-access): a view-only grant,
     * for the Leads list and the lead page, to a user whose lead agent is the lead's
     * referred_by_agent_id. Like the team and RM grants it extends an owned / both scope
     * only; an `added` scope stays "leads I added".
     */
    public static function referrerAccessEnabled(): bool
    {
        return FeatureFlags::enabled('crm.lead-referrer-access');
    }

    public static function isReferrer(Lead $lead, User $user): bool
    {
        if (! self::referrerAccessEnabled() || $lead->referred_by_agent_id === null) {
            return false;
        }

        return in_array((int) $lead->referred_by_agent_id, app(RecordVisibility::class)->agentIdsOf((int) $user->id), true);
    }

    /** ORs "referred by me" into an open where group; a no-op while the flag is off. */
    public static function orWhereReferred(Builder|QueryBuilder $q, User $user, string $table = 'leads'): void
    {
        if (! self::referrerAccessEnabled()) {
            return;
        }
        $ids = app(RecordVisibility::class)->agentIdsOf((int) $user->id);
        if ($ids !== []) {
            $q->orWhereIn("$table.referred_by_agent_id", $ids);
        }
    }
}
