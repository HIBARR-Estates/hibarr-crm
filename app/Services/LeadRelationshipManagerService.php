<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadRelationshipManager;
use App\Models\User;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Scopes\ActiveScope;
use App\Services\Visibility\RecordVisibility;
use App\Traits\RecordsCrmEvents;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * The one place relationship managers (RMs) are added, removed and reconciled.
 *
 * Rows are always written through Eloquent: the application-wide AuditRecorder
 * listens to model events, so using the model is what puts add/remove in the
 * audit log. Never use DB::table() or a query-builder update here.
 */
class LeadRelationshipManagerService
{
    use RecordsCrmEvents;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_AUTOMATION = 'automation';

    /**
     * Make $userId a relationship manager of $lead.
     *
     * Returns null when nothing was added: the user is the owner, is not an
     * active user of the lead's company, or the RM feature is off. An existing
     * row is returned unchanged (idempotent).
     */
    public function assign(
        Lead $lead,
        int $userId,
        string $source = self::SOURCE_MANUAL,
        bool $canSeeCommission = true,
        ?int $assignedBy = null,
    ): ?LeadRelationshipManager {
        if (! app(RecordVisibility::class)->rmEnabled()) {
            return null;
        }

        if ($lead->lead_owner !== null && (int) $lead->lead_owner === $userId) {
            return null;
        }

        $user = User::withoutGlobalScope(ActiveScope::class)->find($userId);
        if ($user === null
            || $user->status !== 'active'
            || (int) $user->company_id !== (int) $lead->company_id) {
            return null;
        }

        $existing = LeadRelationshipManager::query()
            ->where('lead_id', $lead->id)
            ->where('user_id', $userId)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $row = DB::transaction(function () use ($lead, $userId, $source, $canSeeCommission, $assignedBy) {
            return LeadRelationshipManager::create([
                'company_id' => $lead->company_id,
                'lead_id' => $lead->id,
                'user_id' => $userId,
                'assigned_by' => $assignedBy,
                'source' => $source,
                'can_see_commission' => $canSeeCommission,
            ]);
        });

        $this->recordTimeline('lead_relationship_manager_added', $lead, $user, $assignedBy);
        $this->notify($user, $lead, LeadRelationshipManagerAssigned::EVENT_ASSIGNED, $assignedBy);

        return $row;
    }

    /**
     * Reasons these users cannot be added as RMs of $lead (empty when all can).
     * Mirrors the checks assign() makes, so a refusal is never silent.
     *
     * @param  list<int>  $userIds
     * @return list<string>
     */
    public function rejectedCandidates(Lead $lead, array $userIds): array
    {
        $problems = [];

        foreach (array_unique($userIds) as $userId) {
            $user = User::withoutGlobalScope(ActiveScope::class)->find($userId);

            if ($lead->lead_owner !== null && (int) $lead->lead_owner === $userId) {
                $problems[] = __('pages.agent_teams.err_owner', ['name' => $user?->name ?? "#{$userId}"]);
            } elseif ($user === null || (int) $user->company_id !== (int) $lead->company_id) {
                $problems[] = __('pages.agent_teams.err_not_found', ['id' => $userId]);
            } elseif ($user->status !== 'active') {
                $problems[] = __('pages.agent_teams.err_inactive', ['name' => $user->name]);
            }
        }

        return $problems;
    }

    public function remove(Lead $lead, int $userId): bool
    {
        $row = LeadRelationshipManager::query()
            ->where('lead_id', $lead->id)
            ->where('user_id', $userId)
            ->first();
        if ($row === null) {
            return false;
        }

        $row->delete();

        $user = User::withoutGlobalScope(ActiveScope::class)->find($userId);
        if ($user !== null) {
            $this->recordTimeline('lead_relationship_manager_removed', $lead, $user, user()?->id);
        }

        return true;
    }

    /**
     * The owner can never also be an RM. Called whenever lead_owner changes.
     * Deletes per model (not a query-builder delete) so each removal is audited.
     */
    public function dedupeOwner(int $leadId, ?int $ownerId): void
    {
        if ($ownerId === null) {
            return;
        }

        LeadRelationshipManager::query()
            ->where('lead_id', $leadId)
            ->where('user_id', $ownerId)
            ->get()
            ->each->delete();
    }

    /** Bulk variant of dedupeOwner() for the list's "change owner" action. */
    public function dedupeOwnerForLeads(array $leadIds, ?int $ownerId): void
    {
        if ($ownerId === null || $leadIds === []) {
            return;
        }

        LeadRelationshipManager::query()
            ->whereIn('lead_id', $leadIds)
            ->where('user_id', $ownerId)
            ->get()
            ->each->delete();
    }

    /**
     * Merge: the kept lead gains every RM of the duplicate (except its own
     * owner), then the duplicate's rows go.
     */
    public function mergeInto(Lead $primary, Lead $duplicate): void
    {
        $duplicateRows = LeadRelationshipManager::query()->where('lead_id', $duplicate->id)->get();

        foreach ($duplicateRows as $row) {
            $isOwner = $primary->lead_owner !== null && (int) $primary->lead_owner === (int) $row->user_id;
            $alreadyRm = LeadRelationshipManager::query()
                ->where('lead_id', $primary->id)
                ->where('user_id', $row->user_id)
                ->exists();

            if (! $isOwner && ! $alreadyRm) {
                LeadRelationshipManager::create([
                    'company_id' => $primary->company_id,
                    'lead_id' => $primary->id,
                    'user_id' => $row->user_id,
                    'assigned_by' => $row->assigned_by,
                    'source' => $row->source,
                    'can_see_commission' => $row->can_see_commission,
                ]);
            }

            $row->delete();
        }
    }

    /** @return Collection<int, LeadRelationshipManager> */
    public function listFor(Lead $lead): Collection
    {
        return LeadRelationshipManager::query()
            ->where('lead_id', $lead->id)
            ->with(['user'])
            ->orderBy('id')
            ->get();
    }

    /** Presentable shape shared by the endpoint and the lead page payload. */
    public function present(LeadRelationshipManager $row): array
    {
        return [
            'id' => (int) $row->user_id,
            'name' => $row->user?->name,
            'image' => $row->user?->image_url ?? $row->user?->image,
            'source' => $row->source,
            'can_see_commission' => (bool) $row->can_see_commission,
            'assigned_by' => $row->assigned_by !== null ? (int) $row->assigned_by : null,
        ];
    }

    /** Notify the RMs of a lead about a key event (owner change, etc.). */
    public function notifyManagers(Lead $lead, string $event, ?int $exceptUserId = null): void
    {
        if (! app(RecordVisibility::class)->rmEnabled()) {
            return;
        }

        $users = LeadRelationshipManager::query()
            ->where('lead_id', $lead->id)
            ->when($exceptUserId !== null, fn ($q) => $q->where('user_id', '!=', $exceptUserId))
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter();

        foreach ($users as $user) {
            $this->notify($user, $lead, $event, user()?->id);
        }
    }

    private function notify(User $user, Lead $lead, string $event, ?int $actorId): void
    {
        if ($actorId !== null && $actorId === (int) $user->id) {
            return;
        }

        DB::afterCommit(function () use ($user, $lead, $event) {
            try {
                Notification::send($user, new LeadRelationshipManagerAssigned($lead, $event));
            } catch (\Throwable $e) {
                Log::error('Failed to notify lead relationship manager', [
                    'lead_id' => $lead->id,
                    'user_id' => $user->id,
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    private function recordTimeline(string $slug, Lead $lead, User $rm, ?int $actorId): void
    {
        try {
            $this->recordCrmEvent($slug, $lead, [
                'metadata' => [
                    'comment' => $slug === 'lead_relationship_manager_added'
                        ? 'Relationship manager added'
                        : 'Relationship manager removed',
                    'relationship_manager_id' => (int) $rm->id,
                    'relationship_manager_name' => $rm->name,
                    'actor_id' => $actorId,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not record relationship manager timeline event', ['error' => $e->getMessage()]);
        }
    }
}
