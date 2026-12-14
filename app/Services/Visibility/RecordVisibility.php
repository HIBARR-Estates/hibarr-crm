<?php

namespace App\Services\Visibility;

use App\Enums\TeamVisibilityLevel;
use App\Models\AgentTeamMember;
use App\Models\User;
use App\Support\FeatureFlags;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class RecordVisibility
{
    /** @var array<int, array{team_id:int, name:string, role:string, levels:array<string,TeamVisibilityLevel>, member_ids:list<int>}|null> */
    private array $teamMemo = [];

    public function teamsEnabled(): bool
    {
        return FeatureFlags::enabled('crm.agent-teams');
    }

    public function rmEnabled(): bool
    {
        return FeatureFlags::enabled('crm.lead-relationship-managers');
    }

    /**
     * @return array{team_id:int, name:string, role:string, levels:array<string,TeamVisibilityLevel>, member_ids:list<int>}|null
     */
    public function teamOf(int $userId): ?array
    {
        if (array_key_exists($userId, $this->teamMemo)) {
            return $this->teamMemo[$userId];
        }

        if (! $this->teamsEnabled()) {
            return $this->teamMemo[$userId] = null;
        }

        $member = AgentTeamMember::query()->where('user_id', $userId)->first();
        if ($member === null) {
            return $this->teamMemo[$userId] = null;
        }

        $team = $member->team;
        if ($team === null) {
            return $this->teamMemo[$userId] = null;
        }

        /** @var list<int> $memberIds */
        $memberIds = AgentTeamMember::query()
            ->where('team_id', $member->team_id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $levels = [];
        foreach (Entity::cases() as $entity) {
            $column = $entity->column();
            $levels[$entity->value] = $member->role === 'lead'
                ? TeamVisibilityLevel::Manage
                : ($member->{$column} ?? $team->{$column});
        }

        return $this->teamMemo[$userId] = [
            'team_id' => (int) $member->team_id,
            'name' => (string) $team->name,
            'role' => (string) $member->role,
            'levels' => $levels,
            'member_ids' => $memberIds,
        ];
    }

    public function isTeamLead(User|int $user): bool
    {
        $userId = $user instanceof User ? (int) $user->id : $user;
        $team = $this->teamOf($userId);

        return $team !== null && $team['role'] === 'lead';
    }

    /**
     * @return list<int>
     */
    public function teammateIds(User|int $viewer, Entity $entity, Ability $ability): array
    {
        $viewerId = $viewer instanceof User ? (int) $viewer->id : $viewer;

        if ($ability === Ability::Owner) {
            return [];
        }

        $team = $this->teamOf($viewerId);
        if ($team === null) {
            return [];
        }

        if (! $team['levels'][$entity->value]->allows($ability)) {
            return [];
        }

        return array_values(array_diff($team['member_ids'], [$viewerId]));
    }

    public function managedLeadIds(int $userId): Builder
    {
        $query = DB::table('lead_relationship_managers')->select('lead_relationship_managers.lead_id');

        if (! $this->rmEnabled()) {
            return $query->whereRaw('1 = 0');
        }

        // A deactivated RM keeps the row (for reactivation) but not the access.
        return $query
            ->where('lead_relationship_managers.user_id', $userId)
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('users')
                ->whereColumn('users.id', 'lead_relationship_managers.user_id')
                ->where('users.status', 'deactive'));
    }

    /** @var array<int, list<int>> */
    private array $managedLeadIdMemo = [];

    /**
     * Ids of the leads $userId is an (active) RM of, resolved once per request. Lets per-row
     * checks skip their own queries entirely for the common viewer who manages no leads.
     *
     * @return list<int>
     */
    public function managedLeadIdList(int $userId): array
    {
        return $this->managedLeadIdMemo[$userId] ??= $this->managedLeadIds($userId)
            ->pluck('lead_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @var array<int, list<int>> */
    private array $agentIdMemo = [];

    /**
     * The lead agent ids that belong to $userId (the referrer side of referred_by_agent_id),
     * resolved once per request.
     *
     * @return list<int>
     */
    public function agentIdsOf(int $userId): array
    {
        return $this->agentIdMemo[$userId] ??= DB::table('lead_agents')
            ->where('user_id', $userId)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /** @var array<int, bool> */
    private array $hasReferredMemo = [];

    /** Whether any lead (in the current company) was referred by one of $userId's lead agents. */
    public function hasReferredLeads(int $userId): bool
    {
        if (isset($this->hasReferredMemo[$userId])) {
            return $this->hasReferredMemo[$userId];
        }
        $agentIds = $this->agentIdsOf($userId);

        return $this->hasReferredMemo[$userId] = $agentIds !== []
            && \App\Models\Lead::query()->whereIn('leads.referred_by_agent_id', $agentIds)->exists();
    }

    public function isRelationshipManager(int $userId, int $leadId): bool
    {
        if (! $this->rmEnabled()) {
            return false;
        }

        return DB::table('lead_relationship_managers')
            ->where('lead_relationship_managers.user_id', $userId)
            ->where('lead_relationship_managers.lead_id', $leadId)
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('users')
                ->whereColumn('users.id', 'lead_relationship_managers.user_id')
                ->where('users.status', 'deactive'))
            ->exists();
    }
}
