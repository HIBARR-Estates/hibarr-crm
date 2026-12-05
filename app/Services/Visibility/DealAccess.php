<?php

namespace App\Services\Visibility;

use App\Models\Deal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class DealAccess
{
    /** Same set as today's `owned` closure: agent OR participants (+ watchers for View) — widened by team + RM. */
    public static function applyOwned(Builder $q, User $user, Ability $ability, bool $includeParticipants = true): void
    {
        $rv = app(RecordVisibility::class);
        $ids = array_merge([(int) $user->id], $rv->teammateIds($user, Entity::Deals, $ability));
        $q->where(function ($w) use ($ids, $user, $ability, $rv, $includeParticipants) {
            $w->whereHas('leadAgent', fn ($a) => $a->whereIn('user_id', $ids));
            // The deals table and board never matched participants; surfaces that did pass true.
            if ($includeParticipants) {
                $w->orWhereHas('dealParticipants', fn ($p) => $p->whereIn('users.id', $ids));
            }
            if ($ability === Ability::View) {
                $w->orWhereHas('dealWatchers', fn ($x) => $x->where('users.id', $user->id));
            }
            if ($ability !== Ability::Owner && $rv->rmEnabled()) {
                $w->orWhereIn('deals.lead_id', $rv->managedLeadIds((int) $user->id));
            }
        });
    }

    /** Grants beyond the legacy agent/participant/watcher rules. Legacy checks stay in Deal. */
    public static function allows(Deal $deal, int $userId, Ability $ability): bool
    {
        if ($ability === Ability::Owner) {
            return false;
        }
        $rv = app(RecordVisibility::class);
        $participantIds = $deal->relationLoaded('dealParticipants')
            ? $deal->dealParticipants->pluck('id')->all()
            : ($deal->exists ? $deal->dealParticipants()->pluck('users.id')->all() : []);
        $assigned = array_filter(array_merge(
            [$deal->leadAgent?->user_id],
            $participantIds,
        ));
        if (array_intersect(array_map('intval', $assigned), $rv->teammateIds($userId, Entity::Deals, $ability))) {
            return true;
        }

        return $deal->lead_id !== null && $rv->isRelationshipManager($userId, (int) $deal->lead_id);
    }

    /**
     * The Mine / Team pill on the deals list (crm.record-scope-pills); only narrows what the role
     * scope already allows. Mine = deals where I am the agent, a participant or a watcher, or
     * that belong to a lead I manage as relationship manager. Team = deals whose agent or a
     * participant is a teammate, minus anything that is also mine. All = no extra filter.
     */
    public static function applyRecordScope(Builder $q, User $user, string $scope): void
    {
        if ($scope === RecordScope::ALL) {
            return;
        }

        $me = (int) $user->id;
        $rv = app(RecordVisibility::class);
        $mine = function ($w) use ($me, $rv) {
            $w->whereHas('leadAgent', fn ($a) => $a->where('user_id', $me))
                ->orWhereHas('dealParticipants', fn ($p) => $p->where('users.id', $me))
                ->orWhereHas('dealWatchers', fn ($x) => $x->where('users.id', $me));
            if ($rv->rmEnabled()) {
                $w->orWhereIn('deals.lead_id', $rv->managedLeadIds($me));
            }
        };

        if ($scope !== RecordScope::TEAM) {
            $q->where($mine);

            return;
        }

        $mates = $rv->teammateIds($user, Entity::Deals, Ability::View);
        if ($mates === []) {
            $q->whereRaw('1 = 0');

            return;
        }

        $q->where(function ($w) use ($mates) {
            $w->whereHas('leadAgent', fn ($a) => $a->whereIn('user_id', $mates))
                ->orWhereHas('dealParticipants', fn ($p) => $p->whereIn('users.id', $mates));
        })->where($mine, null, null, 'and not');
    }
}
