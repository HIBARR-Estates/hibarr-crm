<?php

namespace App\Services;

use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;
use App\Services\Visibility\Ability;
use App\Services\Visibility\DealAccess;
use App\Services\Visibility\FollowUpAccess;
use App\Services\Visibility\LeadAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class MeetingVisibilityService
{
    /**
     * Meetings visible to a user as creator or JSON participant.
     */
    public static function scopeVisibleToUser(Builder|Relation $query, int $userId): Builder|Relation
    {
        return $query->visibleToUser($userId);
    }

    /** Child flag of crm.agent-teams: the meetings list honours the viewer's role scope. */
    public static function roleScopedList(): bool
    {
        return \App\Support\FeatureFlags::enabled('crm.meetings-role-scoped-list')
            && app(\App\Services\Visibility\RecordVisibility::class)->teamsEnabled();
    }

    /**
     * Meetings workspace / calendar access: personal visibility plus teammate
     * creators and participants (agent-teams meetings level ≥ view).
     */
    public static function scopeAccessibleToUser(Builder|Relation $query, User $user): Builder|Relation
    {
        // crm.meetings-role-scoped-list: the list follows the view_lead_follow_up role scope like every
        // other entity — `all` lists every meeting, `none` lists nothing, and the other scopes (`added`
        // is the usual one; meetings have no owned/both) keep the personal set (creator / participant)
        // plus teammates' per the team's meetings level. Off: personal + teammates for every role.
        if (self::roleScopedList()) {
            $scope = $user->permission('view_lead_follow_up');
            if ($scope === 'all') {
                return $query;
            }
            if ($scope === 'none') {
                return $query->whereRaw('1 = 0');
            }
        }

        $ids = FollowUpAccess::addedByIds($user);

        return $query->where(function ($q) use ($ids, $user) {
            $q->visibleToUser((int) $user->id); // legacy: creator/participant
            $mates = array_values(array_diff($ids, [(int) $user->id]));
            if ($mates) {
                $q->orWhereIn('added_by', $mates);
                if (\App\Services\Visibility\MeetingParticipantIndex::available()) {
                    // Indexed lookup instead of one JSON scan per teammate.
                    $q->orWhereExists(function ($sub) use ($mates) {
                        $sub->selectRaw('1')
                            ->from(\App\Services\Visibility\MeetingParticipantIndex::TABLE.' as mp')
                            ->whereColumn('mp.follow_up_id', 'lead_follow_up.id')
                            ->whereIn('mp.user_id', $mates);
                    });
                } else {
                    foreach ($mates as $id) {
                        $q->orWhereJsonContains('participants', $id)
                            ->orWhereJsonContains('participants', (string) $id);
                    }
                }
            }
        });
    }

    /**
     * The Mine / Team pill on the meetings list (crm.record-scope-pills); only narrows what
     * scopeAccessibleToUser already allows. Mine = created by or including me. Team = created
     * by or including a teammate, minus anything that is also mine. All = no extra filter.
     */
    public static function applyRecordScope(Builder|Relation $query, User $user, string $scope): Builder|Relation
    {
        if ($scope === \App\Services\Visibility\RecordScope::ALL) {
            return $query;
        }

        $me = (int) $user->id;
        if ($scope !== \App\Services\Visibility\RecordScope::TEAM) {
            return $query->where(fn ($w) => $w->visibleToUser($me));
        }

        $mates = app(\App\Services\Visibility\RecordVisibility::class)
            ->teammateIds($user, \App\Services\Visibility\Entity::Meetings, \App\Services\Visibility\Ability::View);
        if ($mates === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where(function ($q) use ($mates) {
                $q->whereIn('added_by', $mates);
                if (\App\Services\Visibility\MeetingParticipantIndex::available()) {
                    $q->orWhereExists(function ($sub) use ($mates) {
                        $sub->selectRaw('1')
                            ->from(\App\Services\Visibility\MeetingParticipantIndex::TABLE.' as mp')
                            ->whereColumn('mp.follow_up_id', 'lead_follow_up.id')
                            ->whereIn('mp.user_id', $mates);
                    });
                } else {
                    foreach ($mates as $id) {
                        $q->orWhereJsonContains('participants', $id)
                            ->orWhereJsonContains('participants', (string) $id);
                    }
                }
            })
            ->where(fn ($w) => $w->visibleToUser($me), null, null, 'and not');
    }

    /** Whether the meetings list can offer "All meetings": the role lists everyone's and the flag makes it so. */
    public static function seesAllMeetings(User $user): bool
    {
        return self::roleScopedList() && $user->permission('view_lead_follow_up') === 'all';
    }

    /**
     * Ensure the meeting creator is included in the participants list.
     *
     * @param  array<int|string>  $participants
     * @return array<int>
     */
    public static function ensureCreatorIsParticipant(array $participants, int $creatorId): array
    {
        $normalized = array_values(array_unique(array_map('intval', array_filter($participants, 'is_numeric'))));

        if (! in_array($creatorId, $normalized, true)) {
            array_unshift($normalized, $creatorId);
        }

        return $normalized;
    }

    /**
     * Force the deal's agent (or the lead's owner) into the participants list
     * when they are NOT the chosen host, so the person actually accountable
     * for the deal/lead is never silently excluded from a meeting they
     * didn't explicitly opt into hosting. Callers are responsible for also
     * marking this id non-removable in the UI — this only guarantees
     * server-side inclusion, not client-side immutability.
     *
     * @param  array<int|string>  $participants
     * @return array<int>
     */
    public static function ensureHostOwnerIsParticipant(array $participants, ?int $hostId, ?int $ownerUserId): array
    {
        $normalized = array_values(array_unique(array_map('intval', array_filter($participants, 'is_numeric'))));

        if ($ownerUserId === null || $ownerUserId === $hostId) {
            return $normalized;
        }

        if (! in_array($ownerUserId, $normalized, true)) {
            array_unshift($normalized, $ownerUserId);
        }

        return $normalized;
    }

    /**
     * The host is tracked separately from participants — never list them
     * twice. Applied last, after ensureCreatorIsParticipant()/
     * ensureHostOwnerIsParticipant(), so it always wins even when the host
     * happens to be the creator or the forced-in deal agent/lead owner.
     *
     * @param  array<int|string>  $participants
     * @return array<int>
     */
    public static function withoutHost(array $participants, ?int $hostId): array
    {
        $normalized = array_values(array_unique(array_map('intval', array_filter($participants, 'is_numeric'))));

        if ($hostId === null) {
            return $normalized;
        }

        return array_values(array_diff($normalized, [$hostId]));
    }

    /**
     * Deals the user may attach when scheduling a meeting from the dashboard or meetings page.
     */
    public static function schedulableDealsQuery(): Builder
    {
        $dealsQuery = Deal::select('id', 'name')
            ->where('next_follow_up', 'yes');

        $viewDealsPermission = user()->permission('view_deals');
        if ($viewDealsPermission !== 'all') {
            $dealRules = [
                'added' => 'deals.added_by',
                'owned' => function ($q, User $user) {
                    DealAccess::applyOwned($q, $user, Ability::View);
                },
            ];
            PermissionService::applyScope($dealsQuery, user(), 'view_deals', $dealRules);
        }

        return $dealsQuery->orderBy('name');
    }

    /**
     * Leads the user may attach when scheduling a meeting from the dashboard or meetings page.
     *
     * Note: unlike deals, leads do not have a next_follow_up column — that flag lives on
     * the deals table after the lead/deal schema split. Lead eligibility is permission-scoped only.
     */
    public static function schedulableLeadsQuery(): Builder
    {
        $leadsQuery = Lead::select('id', 'client_name', 'company_name');

        $viewLeadPermission = user()->permission('view_lead');

        if ($viewLeadPermission === 'none') {
            return $leadsQuery->whereRaw('1 = 0');
        }

        if ($viewLeadPermission === 'owned') {
            LeadAccess::applyOwned($leadsQuery, user(), Ability::View);
        } elseif ($viewLeadPermission === 'added') {
            $leadsQuery->where('added_by', user()->id);
        } elseif ($viewLeadPermission === 'both') {
            $leadsQuery->where(function ($query) {
                LeadAccess::applyOwned($query, user(), Ability::View);
                $query->orWhere('leads.added_by', user()->id);
            });
        }

        return $leadsQuery->orderBy('client_name');
    }

    /**
     * Leads a meeting can be booked against: the ones the viewer may see, plus
     * the lead behind any deal they may schedule on.
     *
     * The schedule dialog starts from a lead, so a person who reaches a deal
     * but not its lead (a narrower lead permission than deal permission)
     * must still find that lead there, or the deal they could always book
     * against would have vanished from the flow. Only the deals the viewer
     * may schedule on are offered under it (`schedulableDealsQuery`).
     */
    public static function bookableLeadsQuery(): Builder
    {
        $viaDeals = self::schedulableDealsQuery()
            ->whereNotNull('lead_id')
            ->reorder()
            ->select('lead_id');

        $viaLeads = self::schedulableLeadsQuery()
            ->reorder()
            ->select('id');

        return Lead::select('id', 'client_name', 'company_name', 'client_email', 'mobile', 'cell', 'lead_owner')
            ->where(function ($query) use ($viaLeads, $viaDeals) {
                $query->whereIn('id', $viaLeads)
                    ->orWhereIn('id', $viaDeals);
            })
            ->orderBy('client_name');
    }
}
