<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Services\LeadRelationshipManagerService;
use App\Services\PermissionService;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Add / remove / list the relationship managers (RMs) of a lead.
 * JSON only: the lead page patches its local state from these responses.
 */
class LeadRelationshipManagerController extends AccountBaseController
{
    public function __construct(private LeadRelationshipManagerService $service)
    {
        parent::__construct();
    }

    public function index(int $leadId): JsonResponse
    {
        $lead = $this->lead($leadId);

        return response()->json(['data' => $this->payload($lead)]);
    }

    public function store(Request $request, int $leadId): JsonResponse
    {
        $lead = $this->lead($leadId);
        $this->authorizeManage($lead);

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer'],
            'can_see_commission' => ['sometimes', 'boolean'],
        ]);

        // Refuse the whole request, with the reason, instead of silently adding nobody.
        $problems = $this->service->rejectedCandidates($lead, array_map('intval', $validated['user_ids']));
        if ($problems !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['user_ids' => $problems]);
        }

        foreach (array_unique($validated['user_ids']) as $userId) {
            $this->service->assign(
                $lead,
                (int) $userId,
                LeadRelationshipManagerService::SOURCE_MANUAL,
                (bool) ($validated['can_see_commission'] ?? true),
                (int) user()->id,
            );
        }

        return response()->json(['data' => $this->payload($lead)]);
    }

    public function destroy(int $leadId, int $userId): JsonResponse
    {
        $lead = $this->lead($leadId);
        $this->authorizeManage($lead);

        $this->service->remove($lead, $userId);

        return response()->json(null, 204);
    }

    private function lead(int $leadId): Lead
    {
        abort_unless(app(RecordVisibility::class)->rmEnabled(), 404);

        $lead = Lead::findOrFail($leadId);
        abort_if((int) $lead->company_id !== (int) company()->id, 404);

        $access = PermissionService::checkAccess(user(), 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);
        abort_unless($access['canAccess'], 403);

        return $lead;
    }

    /** Admin, the lead's owner, or anyone holding manage_lead_relationship_managers. */
    private function authorizeManage(Lead $lead): void
    {
        $user = user();
        $allowed = in_array('admin', user_roles() ?? [], true)
            || ($lead->lead_owner !== null && (int) $lead->lead_owner === (int) $user->id)
            || ! in_array($user->permission('manage_lead_relationship_managers'), [false, null, 'none'], true);

        abort_unless($allowed, 403);
    }

    /** @return list<array<string, mixed>> */
    private function payload(Lead $lead): array
    {
        return $this->service->listFor($lead)
            ->map(fn ($row) => $this->service->present($row))
            ->values()
            ->all();
    }
}
