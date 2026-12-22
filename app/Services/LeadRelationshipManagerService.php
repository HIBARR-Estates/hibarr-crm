<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadRelationshipManager;
use App\Models\User;
use App\Notifications\LeadRelationshipManagerAssigned;
use App\Scopes\ActiveScope;
use App\Services\Visibility\RecordVisibility;
use App\Traits\RecordsCrmEvents;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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

    /** How long the digest counts of an unfinished batched bulk run are kept. */
    private const BULK_RUN_TTL_SECONDS = 7200;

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
        bool $notify = true,
    ): ?LeadRelationshipManager {
        if (! app(RecordVisibility::class)->rmEnabled()) {
            return null;
        }

        if ($lead->lead_owner !== null && (int) $lead->lead_owner === $userId) {
            return null;
        }

        $user = User::withoutGlobalScope(ActiveScope::class)->find($userId);
        if (! $this->isEligible($user, $lead)) {
            return null;
        }

        $existing = LeadRelationshipManager::query()
            ->where('lead_id', $lead->id)
            ->where('user_id', $userId)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $row = $this->createRow($lead, $user, $source, $canSeeCommission, $assignedBy);
        if ($notify) {
            $this->notify($user, $lead, LeadRelationshipManagerAssigned::EVENT_ASSIGNED, $assignedBy);
        }

        return $row;
    }

    /** Writes the row and its timeline event. The caller has already made every eligibility check. */
    private function createRow(Lead $lead, User $user, string $source, bool $canSeeCommission, ?int $assignedBy): LeadRelationshipManager
    {
        $row = LeadRelationshipManager::create([
            'company_id' => $lead->company_id,
            'lead_id' => $lead->id,
            'user_id' => $user->id,
            'assigned_by' => $assignedBy,
            'source' => $source,
            'can_see_commission' => $canSeeCommission,
        ]);

        $this->recordTimeline('lead_relationship_manager_added', $lead, $user, $assignedBy);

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

    /** Admin, the lead's owner, or anyone holding manage_lead_relationship_managers. */
    public function mayManage(Lead $lead, User $user): bool
    {
        return in_array('admin', user_roles() ?? [], true)
            || ($lead->lead_owner !== null && (int) $lead->lead_owner === (int) $user->id)
            || ! in_array($user->permission('manage_lead_relationship_managers'), [false, null, 'none'], true);
    }

    /**
     * Bulk add / remove / replace RMs across leads (the leads list's Bulk update).
     *
     * Always one model write per lead, so every change is audited and timeline-logged,
     * with the same refusals as assign() (owner, inactive, other company). The people
     * and current managers are loaded up front rather than queried again per lead.
     *
     * Each added RM gets ONE digest notification, not one per lead. When the client
     * splits a large run into several requests it passes the same $runId with each;
     * the digest then waits for finishBulkRun().
     *
     * @param  list<int>  $leadIds
     * @param  list<int>  $userIds
     * @param  'add'|'remove'|'replace'  $mode
     * @return array{changed:int, skipped:array<string,int>}
     */
    public function bulkApply(array $leadIds, array $userIds, string $mode, User $actor, bool $canSeeCommission = true, ?string $runId = null): array
    {
        $enabled = app(RecordVisibility::class)->rmEnabled();
        $users = User::withoutGlobalScope(ActiveScope::class)->whereIn('id', $userIds)->get()->keyBy('id');
        $skipped = ['no_permission' => 0, 'owner' => 0, 'already' => 0, 'not_manager' => 0, 'refused' => 0];
        $changed = 0;
        $added = []; // user id => [first lead, count]

        Lead::query()->whereIn('id', $leadIds)->orderBy('id')->chunkById(200, function ($leads) use (
            $userIds, $mode, $actor, $canSeeCommission, $enabled, $users, &$skipped, &$changed, &$added
        ) {
            $managers = LeadRelationshipManager::query()
                ->whereIn('lead_id', $leads->pluck('id'))
                ->get(['lead_id', 'user_id'])
                ->groupBy('lead_id');

            foreach ($leads as $lead) {
                if (! $this->mayManage($lead, $actor)) {
                    $skipped['no_permission']++;

                    continue;
                }

                $current = ($managers[$lead->id] ?? collect())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
                $touched = false;

                if ($mode === 'replace') {
                    foreach (array_diff($current, $userIds) as $userId) {
                        $touched = $this->remove($lead, $userId) || $touched;
                    }
                }

                foreach ($userIds as $userId) {
                    if ($mode === 'remove') {
                        if (! in_array($userId, $current, true)) {
                            $skipped['not_manager']++;
                        } elseif ($this->remove($lead, $userId)) {
                            $touched = true;
                        }

                        continue;
                    }

                    if ($lead->lead_owner !== null && (int) $lead->lead_owner === $userId) {
                        $skipped['owner']++;
                    } elseif (in_array($userId, $current, true)) {
                        $skipped['already']++;
                    } elseif (! $enabled || ! $this->isEligible($users->get($userId), $lead)) {
                        $skipped['refused']++;
                    } else {
                        try {
                            $this->createRow($lead, $users->get($userId), self::SOURCE_MANUAL, $canSeeCommission, (int) $actor->id);
                        } catch (UniqueConstraintViolationException) {
                            // Added by someone else (or a repeated run) since the managers were loaded.
                            $skipped['already']++;

                            continue;
                        }
                        $touched = true;
                        $added[$userId] = [$added[$userId][0] ?? $lead, ($added[$userId][1] ?? 0) + 1];
                    }
                }

                $changed += $touched ? 1 : 0;
            }
        });

        if ($runId === null || ! $this->rememberBulkRun($runId, (int) $actor->id, $added)) {
            foreach ($added as $userId => [$firstLead, $count]) {
                $this->notifyDigest($users->get($userId), $firstLead, $count, (int) $actor->id);
            }
        }

        return ['changed' => $changed, 'skipped' => array_filter($skipped)];
    }

    /**
     * Sends the digests of a batched bulk run, once. Also called when a run stops
     * part-way, possibly while the server is still working on its last batch.
     */
    public function finishBulkRun(string $runId, User $actor): void
    {
        $key = $this->bulkRunKey($runId, (int) $actor->id);

        try {
            $totals = Cache::lock($key.':lock', 10)->block(5, function () use ($key) {
                Cache::put($key.':finished', true, self::BULK_RUN_TTL_SECONDS);

                return Cache::pull($key, []);
            });
        } catch (LockTimeoutException) {
            Log::warning('Lead relationship manager bulk digest skipped: run is locked', ['actor_id' => $actor->id]);

            return;
        }

        foreach ($totals as $userId => [$leadAttributes, $count]) {
            $user = User::withoutGlobalScope(ActiveScope::class)->find($userId);
            // May have been deactivated since the batch ran.
            if ($user !== null && $user->status === 'active') {
                // Not read again: the lead may have been deleted since its batch ran.
                $lead = (new Lead)->setRawAttributes($leadAttributes);
                $this->notifyDigest($user, $lead, $count, (int) $actor->id);
            }
        }
    }

    /**
     * Adds a batch's counts to its run. False when the caller has to send the digest
     * itself: the run was finished before this batch was, or its counts are locked.
     *
     * @param  array<int, array{0: Lead, 1: int}>  $added
     */
    private function rememberBulkRun(string $runId, int $actorId, array $added): bool
    {
        if ($added === []) {
            return true;
        }

        $key = $this->bulkRunKey($runId, $actorId);

        try {
            return Cache::lock($key.':lock', 10)->block(5, function () use ($key, $added) {
                if (Cache::has($key.':finished')) {
                    return false;
                }
                $this->addToBulkRun($key, $added);

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** @param array<int, array{0: Lead, 1: int}> $added */
    private function addToBulkRun(string $key, array $added): void
    {
        $totals = Cache::get($key, []);
        foreach ($added as $userId => [$firstLead, $count]) {
            $totals[$userId] = [
                $totals[$userId][0] ?? array_intersect_key(
                    $firstLead->getAttributes(),
                    array_flip(['id', 'company_id', 'client_name']),
                ),
                ($totals[$userId][1] ?? 0) + $count,
            ];
        }
        Cache::put($key, $totals, self::BULK_RUN_TTL_SECONDS);
    }

    private function bulkRunKey(string $runId, int $actorId): string
    {
        return 'lead-rm-bulk-run:'.$actorId.':'.sha1($runId);
    }

    private function isEligible(?User $user, Lead $lead): bool
    {
        return $user !== null
            && $user->status === 'active'
            && (int) $user->company_id === (int) $lead->company_id;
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

    private function notifyDigest(User $user, Lead $lead, int $count, int $actorId): void
    {
        if ($actorId === (int) $user->id) {
            return;
        }

        try {
            Notification::send($user, new LeadRelationshipManagerAssigned($lead, LeadRelationshipManagerAssigned::EVENT_BULK_ASSIGNED, $count));
        } catch (\Throwable $e) {
            Log::error('Failed to notify lead relationship manager (bulk)', ['user_id' => $user->id, 'error' => $e->getMessage()]);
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
