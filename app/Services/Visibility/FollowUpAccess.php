<?php

namespace App\Services\Visibility;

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
}
