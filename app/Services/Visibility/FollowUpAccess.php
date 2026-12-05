<?php

namespace App\Services\Visibility;

use App\Models\DealFollowUp;
use App\Models\User;

final class FollowUpAccess
{
    /** @return list<int> user ids whose `added_by` meetings I may list: me + teammates (View). */
    public static function addedByIds(User $user): array
    {
        return array_merge(
            [(int) $user->id],
            app(RecordVisibility::class)->teammateIds($user, Entity::Meetings, Ability::View)
        );
    }

    /**
     * Team grant on one meeting: it was created by, or includes, a teammate the viewer's
     * meetings level reaches (View = see it, Manage = change it). Deleting is never granted
     * (Ability::Owner), same as leads. Empty while the agent-teams flag is off.
     */
    public static function allows(DealFollowUp $followUp, User $user, Ability $ability): bool
    {
        if ($ability === Ability::Owner) {
            return false;
        }

        $mates = app(RecordVisibility::class)->teammateIds($user, Entity::Meetings, $ability);
        if ($mates === []) {
            return false;
        }

        if ($followUp->added_by !== null && in_array((int) $followUp->added_by, $mates, true)) {
            return true;
        }

        foreach ((array) ($followUp->participants ?? []) as $participantId) {
            if (is_numeric($participantId) && in_array((int) $participantId, $mates, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an `edit_lead_follow_up = added` role may edit: meetings it created, plus teammates'
     * when its team's meetings level is Manage. (Roles `all` / `none` are decided before this.)
     */
    public static function ownsOrManages(DealFollowUp $followUp, User $user): bool
    {
        return (int) $followUp->added_by === (int) $user->id
            || self::allows($followUp, $user, Ability::Manage);
    }
}
