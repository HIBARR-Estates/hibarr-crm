<?php

namespace App\Services;

use App\Models\AgentTeamMember;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Services\Visibility\RecordVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Team leads hear about their members' leads only if they opted in
 * (agent_team_members.notify_team_events). Never the member themself or the actor.
 */
class TeamLeadNotificationService
{
    public function notifyForOwner(Lead $lead, ?int $ownerId, string $event, ?int $actorId = null): void
    {
        if ($ownerId === null || ! app(RecordVisibility::class)->teamsEnabled()) {
            return;
        }

        $owner = AgentTeamMember::query()->where('user_id', $ownerId)->first();
        if ($owner === null) {
            return;
        }

        $leadUserIds = AgentTeamMember::query()
            ->where('team_id', $owner->team_id)
            ->where('role', 'lead')
            ->where('notify_team_events', true)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => $id === $ownerId || $id === $actorId)
            ->all();

        if ($leadUserIds === []) {
            return;
        }

        DB::afterCommit(function () use ($leadUserIds, $lead, $event) {
            try {
                Notification::send(User::query()->whereIn('id', $leadUserIds)->get(), new LeadRelationshipManagerAssigned($lead, $event));
            } catch (\Throwable $e) {
                Log::warning('Could not notify team leads', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
