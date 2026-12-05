<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;
use App\Services\Visibility\AccessExplainer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin-only: why can a given user see a lead or deal? */
class AccessExplainController extends AccountBaseController
{
    public function show(Request $request, AccessExplainer $explainer): JsonResponse
    {
        $allowed = in_array('admin', user_roles() ?? [], true)
            || ! in_array(user()->permission('manage_agent_teams'), [false, null, 'none'], true);
        abort_unless($allowed, 403);

        $data = $request->validate([
            'type' => ['required', 'in:lead,deal'],
            'id' => ['required', 'integer'],
            'user_id' => ['sometimes', 'integer'],
        ]);

        $viewer = isset($data['user_id'])
            ? User::query()->where('company_id', (int) company()->id)->findOrFail($data['user_id'])
            : user();

        if ($data['type'] === 'lead') {
            $record = Lead::findOrFail($data['id']);
            abort_if((int) $record->company_id !== (int) company()->id, 404);
            $paths = $explainer->explainLead($viewer, $record);
        } else {
            $record = Deal::findOrFail($data['id']);
            abort_if((int) $record->company_id !== (int) company()->id, 404);
            $paths = $explainer->explainDeal($viewer, $record);
        }

        return response()->json(['data' => ['viewer_id' => (int) $viewer->id, 'paths' => $paths]]);
    }
}
