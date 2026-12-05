<?php

namespace App\Services;

use App\Enums\TeamVisibilityLevel;
use App\Models\AgentTeam;
use App\Models\AgentTeamMember;
use App\Models\User;
use App\Scopes\ActiveScope;
use Illuminate\Validation\ValidationException;

/**
 * Teams, members and per-member overrides. Every write goes through Eloquent so
 * the application-wide AuditRecorder logs it. A team may have no lead; nothing
 * here blocks removing the last one (decision D7).
 */
class AgentTeamService
{
    public const ENTITIES = ['leads', 'deals', 'tasks', 'calls', 'meetings'];

    /** @return list<array<string, mixed>> */
    public function listTeams(): array
    {
        return AgentTeam::query()
            ->with(['members.user'])
            ->orderBy('name')
            ->get()
            ->map(fn (AgentTeam $team) => $this->present($team))
            ->values()
            ->all();
    }

    public function present(AgentTeam $team): array
    {
        $members = $team->relationLoaded('members') ? $team->members : $team->members()->with('user')->get();

        $levels = [];
        foreach (self::ENTITIES as $entity) {
            $levels[$entity.'_level'] = $team->{$entity.'_level'}?->value ?? TeamVisibilityLevel::Hidden->value;
        }

        return array_merge([
            'effectiveness' => $this->effectiveness($members),
            'id' => (int) $team->id,
            'name' => $team->name,
            'has_lead' => $members->contains(fn ($m) => $m->role === 'lead'),
            'members_count' => $members->count(),
            'members' => $members->map(fn (AgentTeamMember $m) => $this->presentMember($m))->values()->all(),
        ], $levels);
    }

    /** Role permission that decides each entity's reach (the team level can only widen `owned`/`both`-style scopes). */
    private const ROLE_PERMISSION = [
        'leads' => 'view_lead',
        'deals' => 'view_deals',
        'tasks' => 'view_tasks',
        'meetings' => 'view_lead_follow_up',
        'calls' => 'manage_calls',
    ];

    /**
     * Why a team level may do nothing for some members (grants never lift a role, D1). Per entity:
     * `already_all` members' roles already see everything, `blocked` members' roles cannot be
     * widened (none / added-only), `applies` members the level really changes. The settings
     * screen shows this next to each level so "it changes nothing" is explained, not silent.
     *
     * @param  \Illuminate\Support\Collection<int, AgentTeamMember>  $members
     * @return array<string, array{already_all:int, blocked:int, applies:int}>
     */
    public function effectiveness($members): array
    {
        $out = [];
        foreach (self::ENTITIES as $entity) {
            $out[$entity] = ['already_all' => 0, 'blocked' => 0, 'applies' => 0];
        }

        foreach ($members as $member) {
            $user = $member->user;
            if ($user === null) {
                continue;
            }
            $isAdmin = $user->hasRole('admin');

            foreach (self::ENTITIES as $entity) {
                $scope = $isAdmin ? 'all' : (string) $user->permission(self::ROLE_PERMISSION[$entity]);

                $bucket = match (true) {
                    $scope === 'all' => 'already_all',
                    $entity === 'calls' => 'applies',
                    $entity === 'meetings' => in_array($scope, ['none', ''], true) ? 'blocked' : 'applies',
                    in_array($scope, ['owned', 'both'], true) => 'applies',
                    default => 'blocked',
                };
                $out[$entity][$bucket]++;
            }
        }

        return $out;
    }

    public function presentMember(AgentTeamMember $member): array
    {
        $row = [
            'id' => (int) $member->id,
            'user_id' => (int) $member->user_id,
            'name' => $member->user?->name,
            'image' => $member->user?->image_url ?? $member->user?->image,
            'role' => $member->role,
            'notify_team_events' => (bool) $member->notify_team_events,
        ];
        foreach (self::ENTITIES as $entity) {
            $row[$entity.'_level'] = $member->{$entity.'_level'}?->value; // null = inherit
        }

        return $row;
    }

    /**
     * Creates the team and, when given, its lead (`lead_user_id`) and initial
     * members (`member_ids`) in one transaction, so a user who is already in
     * another team fails the whole request instead of leaving a half-built team.
     */
    public function create(array $data): AgentTeam
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            $team = new AgentTeam(['name' => $data['name']]);
            foreach (self::ENTITIES as $entity) {
                $team->{$entity.'_level'} = $data[$entity.'_level'] ?? TeamVisibilityLevel::Hidden->value;
            }
            $team->company_id = company()?->id;
            $team->added_by = user()?->id;
            $team->save();

            $leadId = isset($data['lead_user_id']) ? (int) $data['lead_user_id'] : null;
            if ($leadId) {
                $this->addMember($team, $leadId, 'lead');
            }
            foreach (array_unique(array_map('intval', $data['member_ids'] ?? [])) as $userId) {
                if ($userId !== $leadId) {
                    $this->addMember($team, $userId, 'member');
                }
            }

            return $team;
        });
    }

    public function update(AgentTeam $team, array $data): AgentTeam
    {
        if (array_key_exists('name', $data)) {
            $team->name = $data['name'];
        }
        foreach (self::ENTITIES as $entity) {
            if (array_key_exists($entity.'_level', $data)) {
                $team->{$entity.'_level'} = $data[$entity.'_level'];
            }
        }
        $team->last_updated_by = user()?->id;
        $team->save();

        return $team;
    }

    public function delete(AgentTeam $team): void
    {
        // One transaction: members are never removed from a team that then fails to delete.
        \Illuminate\Support\Facades\DB::transaction(function () use ($team) {
            $team->members()->get()->each->delete(); // per model so each removal is audited
            $team->delete();
        });
    }

    /** One team per user: a user already in any team is refused. */
    public function addMember(AgentTeam $team, int $userId, string $role = 'member'): AgentTeamMember
    {
        $user = User::withoutGlobalScope(ActiveScope::class)->find($userId);
        if ($user === null || $user->status !== 'active' || (int) $user->company_id !== (int) $team->company_id) {
            throw ValidationException::withMessages(['user_id' => __('messages.userNotFound')]);
        }

        if (AgentTeamMember::query()->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['user_id' => __('pages.agent_teams.err_in_team')]);
        }

        return AgentTeamMember::create([
            'company_id' => $team->company_id,
            'team_id' => $team->id,
            'user_id' => $userId,
            'role' => $role,
        ]);
    }

    public function updateMember(AgentTeamMember $member, array $data): AgentTeamMember
    {
        if (array_key_exists('role', $data)) {
            $member->role = $data['role'];
        }
        if (array_key_exists('notify_team_events', $data)) {
            $member->notify_team_events = (bool) $data['notify_team_events'];
        }
        foreach (self::ENTITIES as $entity) {
            $key = $entity.'_level';
            if (array_key_exists($key, $data)) {
                $member->{$key} = $data[$key]; // null = inherit the team default
            }
        }
        $member->save();

        return $member;
    }

    public function removeMember(AgentTeamMember $member): void
    {
        $member->delete();
    }
}
