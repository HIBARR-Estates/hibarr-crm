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
