<?php

namespace App\Services\Visibility;

use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;

/**
 * "Why can this person see this record?" — lists every grant path that applies,
 * for the admin panel and the page badge. Reads only; never changes access.
 */
final class AccessExplainer
{
    /** @return list<array{path: string, detail?: string}> */
    public function explainLead(User $viewer, Lead $lead): array
    {
        $paths = [];
        $scope = (string) $viewer->permission('view_lead');
        $rv = app(RecordVisibility::class);

        if (in_array('admin', $this->roles($viewer), true)) {
            $paths[] = ['path' => 'admin'];
        }
        if ($scope === 'all') {
            $paths[] = ['path' => 'role_all'];
        }
        if ($lead->lead_owner !== null && (int) $lead->lead_owner === (int) $viewer->id) {
            $paths[] = ['path' => 'owner'];
        }
        if ($lead->added_by !== null && (int) $lead->added_by === (int) $viewer->id) {
            $paths[] = ['path' => 'added_by'];
        }
        if ($rv->isRelationshipManager((int) $viewer->id, (int) $lead->id)) {
            $paths[] = ['path' => 'relationship_manager'];
        }

        return array_merge($paths, $this->teamPaths($viewer, [$lead->lead_owner], Entity::Leads));
    }

    /** @return list<array{path: string, detail?: string}> */
    public function explainDeal(User $viewer, Deal $deal): array
    {
        $paths = [];
        $scope = (string) $viewer->permission('view_deals');
        $rv = app(RecordVisibility::class);

        if (in_array('admin', $this->roles($viewer), true)) {
            $paths[] = ['path' => 'admin'];
        }
        if ($scope === 'all') {
            $paths[] = ['path' => 'role_all'];
        }
        $agentUserId = $deal->leadAgent?->user_id;
        if ($agentUserId !== null && (int) $agentUserId === (int) $viewer->id) {
            $paths[] = ['path' => 'agent'];
        }
        if ($deal->dealParticipants()->where('users.id', $viewer->id)->exists()) {
            $paths[] = ['path' => 'participant'];
        }
        if ($deal->dealWatchers()->where('users.id', $viewer->id)->exists()) {
            $paths[] = ['path' => 'watcher'];
        }
        if ($deal->lead_id !== null && $rv->isRelationshipManager((int) $viewer->id, (int) $deal->lead_id)) {
            $paths[] = ['path' => 'relationship_manager'];
        }

        $assigned = array_merge([$agentUserId], $deal->dealParticipants->pluck('id')->all());

        return array_merge($paths, $this->teamPaths($viewer, $assigned, Entity::Deals));
    }

    /** 'rm' | 'team' when the viewer's access comes ONLY from the new grants, else null. */
    public function accessViaLead(User $viewer, Lead $lead): ?string
    {
        $paths = array_column($this->explainLead($viewer, $lead), 'path');
        $legacy = array_intersect($paths, ['admin', 'role_all', 'owner', 'added_by']);
        if ($legacy !== []) {
            return null;
        }

        return in_array('relationship_manager', $paths, true) ? 'rm' : (array_intersect($paths, ['team_lead', 'team_member']) ? 'team' : null);
    }

    /**
     * @param  list<int|string|null>  $assignedUserIds
     * @return list<array{path: string, detail?: string}>
     */
    private function teamPaths(User $viewer, array $assignedUserIds, Entity $entity): array
    {
        $rv = app(RecordVisibility::class);
        $team = $rv->teamOf((int) $viewer->id);
        if ($team === null) {
            return [];
        }

        $assigned = array_map('intval', array_filter($assignedUserIds, fn ($id) => $id !== null));
        $overlap = array_intersect($assigned, $team['member_ids']);
        if ($overlap === [] || in_array((int) $viewer->id, $assigned, true) && count($overlap) === 1) {
            return [];
        }

        if ($team['role'] === 'lead') {
            return [['path' => 'team_lead', 'detail' => 'manage']];
        }

        $level = $team['levels'][$entity->value];

        return $level->allows(Ability::View)
            ? [['path' => 'team_member', 'detail' => $level->value]]
            : [];
    }

    /** @return list<string> */
    private function roles(User $user): array
    {
        return $user->roles->pluck('name')->all();
    }
}
