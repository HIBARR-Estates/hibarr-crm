<?php

namespace App\Http\Controllers;

use App\Enums\TeamVisibilityLevel;
use App\Models\AgentTeam;
use App\Models\AgentTeamMember;
use App\Services\AgentTeamService;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Admin settings for agent teams (visibility between agents). JSON plus one Inertia page. */
class AgentTeamController extends AccountBaseController
{
    public function __construct(private AgentTeamService $service)
    {
        parent::__construct();
    }

    public function page(): Response
    {
        $this->gate();

        return Inertia::render('Settings/AgentTeams/AgentTeamsPage', [
            'pageTitle' => __('pages.agent_teams.title'),
            'teams' => $this->service->listTeams(),
            'users' => \App\Models\User::query()
                ->where('company_id', (int) company()->id)
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name])
                ->values(),
            'inTeamUserIds' => AgentTeamMember::query()->pluck('user_id')->map(fn ($id) => (int) $id)->values(),
        ]);
    }

    public function index(): JsonResponse
    {
        $this->gate();

        return response()->json(['data' => $this->service->listTeams()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->gate();
        $team = $this->service->create($request->validate($this->teamRules(true)));

        return response()->json(['data' => $this->service->present($team->load('members.user'))], 201);
    }

    public function update(Request $request, int $team): JsonResponse
    {
        $this->gate();
        $model = $this->service->update($this->team($team), $request->validate($this->teamRules(false)));

        return response()->json(['data' => $this->service->present($model->load('members.user'))]);
    }

    public function destroy(int $team): JsonResponse
    {
        $this->gate();
        $this->service->delete($this->team($team));

        return response()->json(null, 204);
    }

    public function addMember(Request $request, int $team): JsonResponse
    {
        $this->gate();
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'role' => ['sometimes', Rule::in(['lead', 'member'])],
        ]);
        $model = $this->team($team);
        $this->service->addMember($model, (int) $data['user_id'], $data['role'] ?? 'member');

        return response()->json(['data' => $this->service->present($model->load('members.user'))], 201);
    }

    public function updateMember(Request $request, int $team, int $member): JsonResponse
    {
        $this->gate();
        $rules = ['role' => ['sometimes', Rule::in(['lead', 'member'])], 'notify_team_events' => ['sometimes', 'boolean']];
        foreach (AgentTeamService::ENTITIES as $entity) {
            $rules[$entity.'_level'] = ['sometimes', 'nullable', Rule::enum(TeamVisibilityLevel::class)];
        }

        $model = $this->team($team);
        $row = AgentTeamMember::query()->where('team_id', $model->id)->findOrFail($member);
        $this->service->updateMember($row, $request->validate($rules));

        return response()->json(['data' => $this->service->present($model->load('members.user'))]);
    }

    public function removeMember(int $team, int $member): JsonResponse
    {
        $this->gate();
        $row = AgentTeamMember::query()->where('team_id', $this->team($team)->id)->findOrFail($member);
        $this->service->removeMember($row);

        return response()->json(null, 204);
    }

    /** Flag on, and an admin or someone holding manage_agent_teams. */
    private function gate(): void
    {
        abort_unless(app(RecordVisibility::class)->teamsEnabled(), 404);

        $allowed = in_array('admin', user_roles() ?? [], true)
            || ! in_array(user()->permission('manage_agent_teams'), [false, null, 'none'], true);
        abort_unless($allowed, 403);
    }

    private function team(int $id): AgentTeam
    {
        $team = AgentTeam::findOrFail($id);
        abort_if((int) $team->company_id !== (int) company()->id, 404);

        return $team;
    }

    /** @return array<string, mixed> */
    private function teamRules(bool $creating): array
    {
        $rules = ['name' => [$creating ? 'required' : 'sometimes', 'string', 'max:191']];
        if ($creating) {
            // Optional at creation so the modal can set the lead and members in one request.
            $rules['lead_user_id'] = ['sometimes', 'nullable', 'integer'];
            $rules['member_ids'] = ['sometimes', 'array'];
            $rules['member_ids.*'] = ['integer', 'distinct'];
        }
        foreach (AgentTeamService::ENTITIES as $entity) {
            $rules[$entity.'_level'] = ['sometimes', Rule::enum(TeamVisibilityLevel::class)];
        }

        return $rules;
    }
}
