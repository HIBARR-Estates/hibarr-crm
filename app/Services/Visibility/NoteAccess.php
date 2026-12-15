<?php

namespace App\Services\Visibility;

use App\Models\DealNote;
use App\Models\LeadNote;
use App\Models\User;

/**
 * Who may edit or delete a lead/deal note, given the user's edit_*_note / delete_*_note scope.
 *
 *  all   — any note
 *  added — notes the user wrote
 *  owned — notes on a record the user may edit: its owner/agent/participant, a teammate with
 *          team Manage (always true for a team lead), a relationship manager, or — lead notes
 *          only — a member a private note is shared with
 *  both  — added OR owned
 *
 * Changing a note is editing the record it sits on, so `owned` uses the Manage ability, not
 * Owner: a team lead can tidy notes on a teammate's lead or deal without being able to delete
 * the lead or deal itself.
 */
final class NoteAccess
{
    public static function allowsLeadNote(LeadNote $note, User $user, string $scope): bool
    {
        return self::decide($scope, (int) $note->added_by === (int) $user->id, function () use ($note, $user) {
            if ($note->members()->where('user_id', $user->id)->exists()) {
                return true;
            }
            $lead = $note->lead;

            return $lead !== null && LeadAccess::allows($lead, $user, Ability::Manage);
        });
    }

    public static function allowsDealNote(DealNote $note, User $user, string $scope): bool
    {
        return self::decide($scope, (int) $note->added_by === (int) $user->id, function () use ($note, $user) {
            $deal = $note->deal;

            return $deal !== null && $deal->hasTeamMemberAccess((int) $user->id);
        });
    }

    /** @param callable(): bool $owns */
    private static function decide(string $scope, bool $added, callable $owns): bool
    {
        return match ($scope) {
            'all' => true,
            'added' => $added,
            'owned' => $owns(),
            'both' => $added || $owns(),
            default => false,
        };
    }
}
