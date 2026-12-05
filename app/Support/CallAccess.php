<?php

namespace App\Support;

use App\Models\User;
use App\Services\Visibility\Ability;
use App\Services\Visibility\Entity;
use App\Services\Visibility\RecordVisibility;

/**
 * Who may do what with calls and call recordings.
 *
 * - make calls: admins, or make_softphone_calls = all|added.
 * - manage calls: admins, or manage_calls = all. Call managers see every
 *   agent's calls (the Calls menu) and may play every recording.
 * - play a recording: the agent who made it (with make calls), or a call
 *   manager. Company and expiry are checked by the recording endpoints.
 */
final class CallAccess
{
    public static function canMakeCalls(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole('admin')
            || in_array($user->permission('make_softphone_calls'), ['all', 'added'], true);
    }

    public static function canManageCalls(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole('admin') || $user->permission('manage_calls') === 'all';
    }

    /**
     * Teammates whose calls $user may see through the team's calls level (crm.team-calls on top
     * of crm.agent-teams). Never includes $user. Empty when off, outside a team, or hidden.
     *
     * @return list<int>
     */
    public static function teamCallUserIds(?User $user): array
    {
        if ($user === null || ! FeatureFlags::enabled('crm.team-calls')) {
            return [];
        }

        return app(RecordVisibility::class)->teammateIds($user, Entity::Calls, Ability::View);
    }

    /** The Calls page: call managers, or anyone whose team lets them see teammates' calls. */
    public static function canOpenCallsPage(?User $user): bool
    {
        return self::canManageCalls($user) || self::teamCallUserIds($user) !== [];
    }

    /**
     * Whom a call-log request is about: null = every call (call managers' default), else the
     * agents whose calls to list. 'team' = teammates only; anything else = the viewer's own.
     * Anything the viewer may not see falls back to their own calls.
     *
     * @return list<int>|null
     */
    public static function resolveUserScope(?User $user, ?string $scope): ?array
    {
        $mine = $user !== null ? [(int) $user->id] : [];

        if ($scope === 'team') {
            $team = self::teamCallUserIds($user);

            return $team !== [] ? $team : $mine;
        }
        if ($scope === 'all' || ($scope === null && self::canManageCalls($user))) {
            return self::canManageCalls($user) ? null : $mine;
        }

        return $mine;
    }

    /** Whether $user may play a recording owned by $ownerId (company and expiry checked elsewhere). */
    public static function canPlayRecording(?User $user, ?int $ownerId): bool
    {
        if ($user === null) {
            return false;
        }

        if (self::canManageCalls($user)) {
            return true;
        }

        if ($ownerId !== null && in_array($ownerId, self::teamCallUserIds($user), true)) {
            return true;
        }

        return self::canMakeCalls($user)
            && $ownerId !== null
            && (int) $user->id === $ownerId;
    }
}
