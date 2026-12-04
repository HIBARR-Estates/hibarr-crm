<?php

namespace App\Services\Visibility;

use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who, beyond admins and partner-network managers, may see a deal's commission
 * figures: the team lead of the deal agent's team, and the lead's relationship
 * managers who were granted it. Watchers and plain teammates never do.
 *
 * Deliberately not the house margin: that stays with
 * PermissionGates::canViewFullDealCommission().
 */
final class CommissionAccess
{
    public static function grantsCommissionView(User $viewer, Deal $deal): bool
    {
        $rv = app(RecordVisibility::class);

        if ($rv->isTeamLead($viewer)) {
            $agentUserId = $deal->leadAgent?->user_id;
            $team = $rv->teamOf((int) $viewer->id);
            if ($agentUserId !== null
                && $team !== null
                && in_array((int) $agentUserId, $team['member_ids'], true)) {
                return true;
            }
        }

        if ($deal->lead_id !== null && $rv->rmEnabled()) {
            return DB::table('lead_relationship_managers')
                ->where('lead_id', $deal->lead_id)
                ->where('user_id', $viewer->id)
                ->where('can_see_commission', true)
                ->exists();
        }

        return false;
    }
}
