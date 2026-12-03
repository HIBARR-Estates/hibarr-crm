<?php

namespace App\Observers;

use App\Events\LeadEvent;
use App\Models\Lead;
use App\Models\LeadLifecycleStatus;
use App\Models\UniversalSearch;
use App\Models\User;
use App\Notifications\LeadImported;
use App\Notifications\LeadOwnerAssigned;
use App\Services\DealAutomationService;
use App\Services\LeadContactMethodService;
use App\Services\LeadLifecycleStatusService;
use App\Services\LeadNotificationService;
use App\Services\FinancialAssessment\FinancialAssessmentRetention;
use App\Services\LeadAutomationService;
use App\Services\MlmNotificationService;
use App\Support\LeadMergeContext;
use App\Services\SallyInsightRetentionService;
use App\Traits\HasDynamicTranslations;
use App\Traits\RecordsCrmEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class LeadObserver
{
    use RecordsCrmEvents;

    private static int $timelineEventsSuppressed = 0;

    /**
     * Run $callback without this observer's timeline events (lead_created,
     * lead_updated, lead_lifecycle_status_changed, lead_owner_changed).
     * Automations and notifications still run. The external contact/deal API
     * and gRPC use this so LeadApiChangeRecorder is the one place that records
     * their writes, whether or not the save was observed.
     */
    public static function withoutTimelineEvents(callable $callback): mixed
    {
        self::$timelineEventsSuppressed++;

        try {
            return $callback();
        } finally {
            self::$timelineEventsSuppressed--;
        }
    }

    private function recordTimelineEvent(string $slug, Lead $lead, array $extra): void
    {
        if (self::$timelineEventsSuppressed > 0) {
            return;
        }

        $this->recordCrmEvent($slug, $lead, $extra);
    }

    public function saving(Lead $lead)
    {
        if (! isRunningInConsoleOrSeeding()) {
            $userID = (! is_null(user())) ? user()->id : null;
            $lead->last_updated_by = $userID;
        }

        // Stamp the assignment clock whenever the lead lands on an owner. Set in
        // saving() (not updated()) so it persists in the same write.
        if ($lead->isDirty('lead_owner') && $lead->lead_owner) {
            $lead->assigned_at = now();
        }

        // The referrer drives partner commission attribution, so it is write-once:
        // it can be filled when missing, never reassigned or cleared. Guarded here
        // rather than in the controller so every writer (UI, import, API) is covered.
        if ($lead->exists
            && $lead->isDirty('referred_by_agent_id')
            && $lead->getOriginal('referred_by_agent_id') !== null
        ) {
            throw new \RuntimeException(__('messages.leadReferrerImmutable'));
        }

    }

    public function creating(Lead $leadContact)
    {
        $leadContact->hash = md5(microtime());

        if (! isRunningInConsoleOrSeeding()) {
            if (request()->has('added_by')) {
                $leadContact->added_by = request('added_by');

            } else {
                $userID = (! is_null(user())) ? user()->id : null;
                $leadContact->added_by = $userID;
            }
        }

        if (company()) {
            $leadContact->company_id = company()->id;
        }

        app(LeadLifecycleStatusService::class)->applyDefaultIfMissing($leadContact);
    }

    public function created(Lead $leadContact)
    {
        $this->syncContactMethods($leadContact);

        HasDynamicTranslations::dispatchDynamicTranslation($leadContact, false);

        if (! isRunningInConsoleOrSeeding()) {

            if (! session()->has('is_imported')) {

                DB::afterCommit(function () use ($leadContact) {
                    try {
                        event(new LeadEvent($leadContact, 'NewLeadCreated'));
                    } catch (\Throwable $e) {
                        \Log::error('Failed to notify admins of new lead after commit', [
                            'lead_id' => $leadContact->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                });
            } else {

                if (session('leads_count') == (session('total_leads'))) {

                    info('check');
                    $admins = User::allAdmins(company()->id);
                    $importedLeads = session('leads', []);
                    Notification::send($admins, new LeadImported([
                        'importedByName' => user()?->name ?? '',
                        'importCount' => count($importedLeads),
                        'failedCount' => max(0, (int) session('total_leads', 0) - count($importedLeads)),
                        'sourceName' => 'CSV Import',
                        'importedAt' => now()->format(company()->date_format),
                    ]));
                }

            }
        }

        // ── CRM Event: lead_created ──
        $this->recordTimelineEvent('lead_created', $leadContact, [
            'metadata' => [
                'comment' => 'New lead created'.(session()->has('is_imported') ? ' (imported)' : ''),
                'client_name' => $leadContact->client_name,
                'company_name' => $leadContact->company_name,
            ],
        ]);

        if (! isRunningInConsoleOrSeeding()) {
            app(DealAutomationService::class)->processLead($leadContact, 'lead_created');
        }

        if (! isRunningInConsoleOrSeeding() && $leadContact->referred_by_agent_id) {
            DB::afterCommit(function () use ($leadContact) {
                $lead = $leadContact->fresh(['referredByAgent']);
                if (! $lead?->referredByAgent) {
                    return;
                }

                app(MlmNotificationService::class)->notifyReferralCodeUsed(
                    $lead,
                    $lead->referredByAgent,
                    user()?->id,
                );
            });
        }

        app(LeadAutomationService::class)->process($leadContact, 'lead_created');
    }

    public function deleting(Lead $leadContact)
    {
        $notifyData = [
            'App\Notifications\LeadAgentAssigned',
            'App\Notifications\NewDealCreated',
            'App\Notifications\NewLeadCreated',
            'App\Notifications\LeadImported',
            'App\Notifications\LeadOwnerAssigned',
            'App\Notifications\LeadDeleted',
            'App\Notifications\LeadFollowUpOverdue',
        ];
        \App\Models\Notification::deleteNotification($notifyData, $leadContact->id);

        // A merge soft-deletes the duplicate; LeadMergeService sends its own
        // "Lead merged" notice, so "Lead removed from pipeline" is not sent.
        if (! isRunningInConsoleOrSeeding() && ! LeadMergeContext::involves((int) $leadContact->id)) {
            $lead = $leadContact;
            $deletedByUser = user();
            DB::afterCommit(function () use ($lead, $deletedByUser) {
                try {
                    app(LeadNotificationService::class)->notifyLeadDeleted($lead, $deletedByUser);
                } catch (\Throwable $e) {
                    \Log::error('Failed to notify lead deletion after commit', [
                        'lead_id' => $lead->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
        }
    }

    public function deleted(Lead $leadContact)
    {
        // Transcripts are client conversations, so they go with the lead. This
        // has to happen here rather than through a cascadeOnDelete foreign key
        // because Lead soft-deletes, so the database never fires one. A merge
        // moves them to the kept lead first; nothing is purged for it.
        try {
            if (! LeadMergeContext::involves($leadContact->id)) {
                app(SallyInsightRetentionService::class)->purgeForLead($leadContact->id);
            }
        } catch (\Illuminate\Database\QueryException $e) {
            \Log::warning('Failed to purge Sally insights for lead ID '.$leadContact->id.': '.$e->getMessage());

            // Schedule a durable retry so a transient DB failure doesn't leave
            // orphaned insights behind; remaining cleanup continues below.
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(
                new \App\Jobs\PurgeSallyInsightRetentionJob('lead', $leadContact->id)
            );
        }

        // Financial assessments are erased with the lead (a merge moves them to the kept lead first).
        try {
            if (! LeadMergeContext::involves($leadContact->id)) {
                app(FinancialAssessmentRetention::class)->purgeForLead((int) $leadContact->id);
            }
        } catch (\Throwable $e) {
            \Log::error('Failed to erase financial assessments for lead ID '.$leadContact->id.': '.$e->getMessage());
        }

        try {
            UniversalSearch::where('searchable_id', $leadContact->id)
                ->where('module_type', 'lead')
                ->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            // Log the error but don't let it block the deletion
            \Log::warning('Failed to clean up universal_search for lead ID '.$leadContact->id.': '.$e->getMessage());
        }
    }

    public function updated(Lead $leadContact)
    {
        if ($leadContact->wasChanged(['client_email', 'mobile', 'cell', 'office'])) {
            $this->syncContactMethods($leadContact);
        }

        HasDynamicTranslations::dispatchDynamicTranslation($leadContact, true);

        // A merge's own saves (the kept lead and the duplicate) are not edits
        // by a person, so they run no lead or deal automations.
        $merging = LeadMergeContext::involves((int) $leadContact->id);

        if (! $merging) {
            app(LeadAutomationService::class)->process($leadContact, 'lead_updated');
        }

        if (isRunningInConsoleOrSeeding()) {
            return;
        }

        if (! $merging) {
            app(DealAutomationService::class)->processLead($leadContact, 'lead_updated');
        }

        if ($leadContact->wasChanged('temperature')) {
            $from = $leadContact->getOriginal('temperature');
            $to = $leadContact->temperature;

            // ── CRM Event: lead_updated (manual temperature change) ──
            $this->recordTimelineEvent('lead_updated', $leadContact, [
                'metadata' => [
                    'comment' => 'Lead temperature changed',
                    'from_temperature' => $from instanceof \App\Enums\LeadTemperature ? $from->value : $from,
                    'to_temperature' => $to instanceof \App\Enums\LeadTemperature ? $to->value : $to,
                ],
            ]);
        }

        if ($leadContact->wasChanged('lead_lifecycle_status_id')) {
            $fromId = $leadContact->getOriginal('lead_lifecycle_status_id');
            $toId = $leadContact->lead_lifecycle_status_id;

            $statuses = LeadLifecycleStatus::whereIn('id', array_filter([$fromId, $toId]))
                ->get()
                ->keyBy('id');

            // ── CRM Event: lead_lifecycle_status_changed ──
            $this->recordTimelineEvent('lead_lifecycle_status_changed', $leadContact, [
                'metadata' => [
                    'comment' => 'Lifecycle status changed from '
                        .($statuses->get($fromId)?->label ?? 'none')
                        .' to '.($statuses->get($toId)?->label ?? 'none'),
                    'from_status_id' => $fromId,
                    'to_status_id' => $toId,
                    'from_status_key' => $statuses->get($fromId)?->key,
                    'to_status_key' => $statuses->get($toId)?->key,
                ],
            ]);
        }

        if (! $leadContact->wasChanged('lead_owner')) {
            return;
        }

        $newOwnerId = $leadContact->lead_owner;
        if (! $newOwnerId) {
            return;
        }

        $oldOwnerId = $leadContact->getOriginal('lead_owner');
        if ($oldOwnerId === $newOwnerId) {
            return;
        }

        // The owner can never also be a relationship manager; the other RMs are told who owns the lead now.
        $rmService = app(\App\Services\LeadRelationshipManagerService::class);
        $rmService->dedupeOwner((int) $leadContact->id, (int) $newOwnerId);
        $rmService->notifyManagers($leadContact, \App\Notifications\LeadRelationshipManagerAssigned::EVENT_OWNER_CHANGED, (int) $newOwnerId);
        app(\App\Services\TeamLeadNotificationService::class)->notifyForOwner($leadContact, (int) $newOwnerId, \App\Notifications\LeadRelationshipManagerAssigned::EVENT_TEAM_LEAD_ASSIGNED, user()?->id);

        // A new owner starts a contact clock that was waiting for one, or takes over a running one.
        app(\App\Services\LeadContactSlaService::class)->safely(
            fn () => app(\App\Services\LeadContactSlaService::class)->ownerAssigned($leadContact)
        );

        $newOwner = User::find($newOwnerId);
        if (! $newOwner) {
            return;
        }

        $actorId = user()?->id;
        // An owner change made by a merge is announced in the "Lead merged"
        // notice (which names the new owner), not a separate email.
        DB::afterCommit(function () use ($newOwner, $leadContact, $oldOwnerId, $actorId, $merging) {
            if ($merging) {
                return;
            }
            try {
                // Skip when the assignee is the one who made the change (incl. admins).
                if ($actorId !== null && (int) $actorId === (int) $newOwner->id) {
                    return;
                }

                Notification::send($newOwner, new LeadOwnerAssigned($leadContact, $oldOwnerId));
            } catch (\Throwable $e) {
                \Log::error('Failed to notify lead owner after assignment', [
                    'lead_id' => $leadContact->id,
                    'owner_id' => $newOwner->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });

        // ── CRM Event: lead_owner_changed ──
        $this->recordTimelineEvent('lead_owner_changed', $leadContact, [
            'metadata' => [
                'comment' => 'Lead owner changed',
                'from_owner_id' => $oldOwnerId,
                'to_owner_id' => $newOwnerId,
                'new_owner_name' => $newOwner->name,
            ],
        ]);
    }

    private function syncContactMethods(Lead $lead): void
    {
        app(LeadContactMethodService::class)->syncFromLeadColumns($lead);
    }
}
