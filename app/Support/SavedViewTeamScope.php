<?php

namespace App\Support;

use App\Services\Visibility\RecordVisibility;
use Illuminate\Validation\ValidationException;

/**
 * Saved-view "team" scope = shared with the viewer's agent team. (The older
 * company-wide share is now 'global'.) A view shared with a team remembers
 * that team's id; someone outside any team cannot create one.
 */
final class SavedViewTeamScope
{
    public static function viewerTeamId(int $userId): ?int
    {
        return app(RecordVisibility::class)->teamOf($userId)['team_id'] ?? null;
    }

    /** team_id to store for a view saved with $visibility; throws if 'team' without a team. */
    public static function teamIdFor(string $visibility): ?int
    {
        if ($visibility !== 'team') {
            return null;
        }

        $teamId = self::viewerTeamId((int) user()->id);
        if ($teamId === null) {
            throw ValidationException::withMessages(['visibility' => __('pages.agent_teams.err_no_team')]);
        }

        return $teamId;
    }
}
