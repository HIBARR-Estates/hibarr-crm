<?php

namespace App\Services;

use App\Enums\IntegrationOrigin;
use App\Events\DealWonEvent;
use App\Mail\DealAutomationTemplateEmail;
use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\DealAutomationAction;
use App\Models\DealAutomationLog;
use App\Models\DealAutomationPendingRun;
use App\Models\DealNote;
use App\Models\EmailDeliveryLog;
use App\Models\Lead;
use App\Models\LeadNote;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\FinancialAssessment\FinancialAutomationFields;
use App\Services\Notifications\MailDeliveryRecorder;
use App\Services\Notifications\UnsClient;
use App\Support\AutomationV2Feature;
use App\Traits\RecordsCrmEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class DealAutomationService
{
    /** Deal columns for the manual value adjustments — setting one recomputes the deal's value. */
    private const DEAL_ADJUSTMENT_FIELDS = ['discount_value', 'deduction_amount', 'deduction_note'];

    use RecordsCrmEvents;

    protected FieldResolverService $fieldResolver;

    protected ConditionEvaluatorService $conditionEvaluator;

    protected MailDeliveryRecorder $mailDeliveryRecorder;

    /**
     * The execution currently running, stamped on every log row it writes so
     * a multi-action automation reads as one run with N steps instead of N
     * runs. Set by executeActions() and never read outside it — actions run
     * synchronously to completion within a single call, so there is never
     * more than one live execution per service instance.
     */
    protected ?string $currentRunId = null;

    /**
     * The trigger that started the execution currently running, carried onto
     * any resume row a mid-sequence wait queues so the paid-deal exclusion is
     * judged against the firing trigger (not the automation's configured one,
     * which is null for "any trigger" automations).
     */
    protected ?string $currentTrigger = null;

    public function __construct(
        FieldResolverService $fieldResolver,
        ConditionEvaluatorService $conditionEvaluator,
        MailDeliveryRecorder $mailDeliveryRecorder
    ) {
        $this->fieldResolver = $fieldResolver;
        $this->conditionEvaluator = $conditionEvaluator;
        $this->mailDeliveryRecorder = $mailDeliveryRecorder;
    }

    /**
     * Fully locked deals, and deals the client has already paid through a
     * payment request, never run automations.
     */
    protected function isExcludedFromAutomations(Deal $deal, ?string $trigger = null): bool
    {
        if ($deal->is_locked) {
            return true;
        }

        // A payment-received automation exists precisely for the moment a deal
        // becomes paid, so the paid-deal exclusion below must not apply to it
        // (otherwise e.g. the Meta Purchase event could never be sent).
        if ($trigger === DealAutomation::TRIGGER_DEAL_PAYMENT_RECEIVED) {
            return false;
        }

        return \App\Support\FeatureFlags::enabled('packages.online-payment')
            && app(DealPaymentService::class)->hasPaidRequest($deal);
    }

    /**
     * Process deal-subject automations for a deal based on its current state
     * and an optional trigger. Matches automations scoped to the deal's own
     * pipeline as well as ones with no pipeline scope (run for any pipeline).
     */
    public function process(Deal $deal, ?string $trigger = null, array $context = []): void
    {
        // Skip automation for fully locked deals and for deals the client has
        // already paid through a payment request. A commission-locked deal
        // (commission already paid/distributed) on its own still allows
        // automations to run.
        if ($this->isExcludedFromAutomations($deal, $trigger)) {
            Log::info("Skipping automations for locked or paid Deal ID: {$deal->id}");

            return;
        }

        Log::info("Processing automations for Deal ID: {$deal->id}, Trigger: ".($trigger ?? 'None'));

        $automations = $this->getAutomations($deal->lead_pipeline_id, $trigger, DealAutomation::SUBJECT_DEAL);

        foreach ($automations as $automation) {
            if (! AutomationV2Feature::supportsAutomation($automation)) {
                AutomationV2Feature::warnIfUnsupported($automation);

                continue;
            }

            if (! $this->matchesTriggerScope($automation, $context)) {
                continue;
            }

            if ($this->evaluateConditions($deal, $automation)) {
                Log::info("Automation matched: {$automation->name} (ID: {$automation->id})");
                $this->dispatchOrWait($deal, $automation, $trigger);
            }
        }
    }

    /**
     * Process lead-subject automations for a lead based on its current state
     * and an optional trigger. Leads aren't pipeline-scoped.
     */
    public function processLead(Lead $lead, ?string $trigger = null, array $context = []): void
    {
        if (! AutomationV2Feature::enabled()) {
            return;
        }

        Log::info("Processing automations for Lead ID: {$lead->id}, Trigger: ".($trigger ?? 'None'));

        $automations = $this->getAutomations(null, $trigger, DealAutomation::SUBJECT_LEAD);

        foreach ($automations as $automation) {
            if (! AutomationV2Feature::supportsAutomation($automation)) {
                AutomationV2Feature::warnIfUnsupported($automation);

                continue;
            }

            if (! $this->matchesTriggerScope($automation, $context)) {
                continue;
            }

            if ($this->evaluateConditions($lead, $automation)) {
                Log::info("Automation matched: {$automation->name} (ID: {$automation->id})");
                $this->dispatchOrWait($lead, $automation, $trigger);
            }
        }
    }

    /**
     * Run one date_based automation against a single matched subject (see
     * ProcessAutomationDateTriggers for how subjects are matched). Conditions
     * still apply — a birthday automation with condition temperature = hot
     * only fires for hot leads.
     */
    public function runDateBased(Deal|Lead $subject, DealAutomation $automation): void
    {
        if (! AutomationV2Feature::enabled()) {
            return;
        }

        if ($subject instanceof Deal && $this->isExcludedFromAutomations($subject)) {
            Log::info("Skipping date-based automation for locked or paid Deal ID: {$subject->id}");

            return;
        }

        if (! $this->evaluateConditions($subject, $automation)) {
            Log::info("Date-based automation conditions not met: {$automation->name} (ID: {$automation->id})");

            return;
        }

        Log::info("Date-based automation matched: {$automation->name} (ID: {$automation->id})");
        $this->dispatchOrWait($subject, $automation, DealAutomation::TRIGGER_DATE_BASED);
    }

    /** Outcomes of runManual(). */
    public const MANUAL_RAN = 'ran';

    public const MANUAL_QUEUED = 'queued';

    public const MANUAL_ALREADY_QUEUED = 'already_queued';

    public const MANUAL_DUPLICATE = 'duplicate';

    public const MANUAL_INACTIVE = 'inactive';

    public const MANUAL_WRONG_SUBJECT = 'wrong_subject';

    public const MANUAL_OUT_OF_SCOPE = 'out_of_scope';

    public const MANUAL_EXCLUDED = 'excluded';

    public const MANUAL_CONDITIONS_NOT_MET = 'conditions_not_met';

    /**
     * Run one automation by hand against one lead or deal — whatever the automation's own trigger
     * is, so an admin can fire it for a record that missed its trigger, or use a "manual" trigger
     * automation as a button.
     *
     * Everything that makes an automation safe still applies: it must be active and match the
     * record's kind (and pipeline, for a deal), locked/paid deals are left alone, its conditions
     * must hold, and a configured wait is honoured (the run is queued, not skipped). Only the
     * trigger is bypassed. Rows land in the same run history as any other run, under one run id.
     *
     * @return array{outcome: string, run_id: string|null}
     */
    public function runManual(Deal|Lead $subject, DealAutomation $automation): array
    {
        $result = fn (string $outcome, ?string $runId = null): array => ['outcome' => $outcome, 'run_id' => $runId];

        $subjectType = $subject instanceof Lead ? DealAutomation::SUBJECT_LEAD : DealAutomation::SUBJECT_DEAL;

        if (! $automation->active) {
            return $result(self::MANUAL_INACTIVE);
        }

        if (($automation->subject_type ?? DealAutomation::SUBJECT_DEAL) !== $subjectType) {
            return $result(self::MANUAL_WRONG_SUBJECT);
        }

        if ($subject instanceof Deal
            && $automation->pipeline_id !== null
            && (int) $automation->pipeline_id !== (int) $subject->lead_pipeline_id) {
            return $result(self::MANUAL_OUT_OF_SCOPE);
        }

        if ($subject instanceof Deal && $this->isExcludedFromAutomations($subject, DealAutomation::TRIGGER_MANUAL)) {
            return $result(self::MANUAL_EXCLUDED);
        }

        if (! $this->evaluateConditions($subject, $automation)) {
            return $result(self::MANUAL_CONDITIONS_NOT_MET);
        }

        Log::info("Automation run manually: {$automation->name} (ID: {$automation->id}) on {$subjectType} ID: {$subject->id}");

        // A run already waiting (before or midway through its steps) is not started a second time.
        if ($this->hasPendingRun($subject, $automation)) {
            return $result(self::MANUAL_ALREADY_QUEUED);
        }

        // Same double-click guard for both paths: two near-simultaneous clicks must not race on the
        // pending-run insert (one would error although the run is queued) or on an immediate run.
        if (! $this->claimImmediateRun($subject, $automation, DealAutomation::TRIGGER_MANUAL)) {
            return $result(self::MANUAL_DUPLICATE);
        }

        if (AutomationV2Feature::enabled() && $this->automationWaitSeconds($automation) > 0) {
            $pending = DealAutomationPendingRun::firstOrCreate([
                'deal_automation_id' => $automation->id,
                'subject_type' => $subjectType,
                'subject_id' => $subject->id,
            ], [
                'company_id' => $subject->company_id,
                'trigger' => DealAutomation::TRIGGER_MANUAL,
                'run_at' => now()->addSeconds($this->automationWaitSeconds($automation)),
            ]);

            return $result($pending->wasRecentlyCreated ? self::MANUAL_QUEUED : self::MANUAL_ALREADY_QUEUED);
        }

        try {
            $finished = $this->executeActions($subject, $automation, null, null, DealAutomation::TRIGGER_MANUAL);
        } catch (\Throwable $e) {
            // A run that failed must not suppress its own retry.
            Cache::forget($this->immediateRunKey($subject, $automation, DealAutomation::TRIGGER_MANUAL));

            throw $e;
        }

        // A wait step mid-sequence queued the rest for later — the run is still open.
        return $result($finished ? self::MANUAL_RAN : self::MANUAL_QUEUED, $this->currentRunId);
    }

    /**
     * Either execute the automation's actions now, or — when a wait is
     * configured — queue a pending run for later. Conditions were already
     * met here; they are checked AGAIN at execution time (see runPending())
     * because the deal/lead may have changed during the wait.
     *
     * Only one pending run per automation+subject can exist at a time, so
     * triggers that fire on every save (deal_updated etc.) can't stack
     * duplicates while one is already waiting.
     */
    protected function dispatchOrWait(Deal|Lead $subject, DealAutomation $automation, ?string $trigger): void
    {
        $waitSeconds = AutomationV2Feature::enabled()
            ? $this->automationWaitSeconds($automation)
            : 0;

        if ($waitSeconds <= 0) {
            // The wait path below is naturally deduped by DealAutomationPendingRun's
            // unique index, but immediate execution has no such guard — two
            // near-simultaneous saves for the same deal/lead (a double form
            // submit, two requests firing close together) each independently
            // match conditions and would otherwise both run the full action
            // list, creating duplicate tasks/notes/stage-transitions. A short
            // per-(automation, subject, trigger) lock closes double-submit gaps
            // without blocking a different trigger for the same record.
            if (AutomationV2Feature::enabled() && ! $this->claimImmediateRun($subject, $automation, $trigger)) {
                $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";
                Log::info("Skipping duplicate immediate run for '{$automation->name}' (ID: {$automation->id}) — already ran moments ago for {$label}.");

                return;
            }

            try {
                $this->executeActions($subject, $automation, null, null, $trigger);
            } catch (\Throwable $e) {
                // A run that failed must not suppress its own retry: release the claim before surfacing it.
                Cache::forget($this->immediateRunKey($subject, $automation, $trigger));

                throw $e;
            }

            return;
        }

        try {
            DealAutomationPendingRun::firstOrCreate([
                'deal_automation_id' => $automation->id,
                'subject_type' => $subject instanceof Lead ? DealAutomation::SUBJECT_LEAD : DealAutomation::SUBJECT_DEAL,
                'subject_id' => $subject->id,
            ], [
                'company_id' => $subject->company_id,
                'trigger' => $trigger,
                'run_at' => now()->addSeconds($waitSeconds),
            ]);
        } catch (\Exception $e) {
            Log::error("Failed to queue waited automation '{$automation->name}' (ID: {$automation->id})", [
                'subject_type' => $subject instanceof Lead ? 'lead' : 'deal',
                'subject_id' => $subject->id,
                'exception' => $e->getMessage(),
            ]);

            return;
        }

        Log::info("Automation queued to run after wait: {$automation->name} (ID: {$automation->id}), at ".now()->addSeconds($waitSeconds)->toDateTimeString());
    }

    protected function hasPendingRun(Deal|Lead $subject, DealAutomation $automation): bool
    {
        return DealAutomationPendingRun::where('deal_automation_id', $automation->id)
            ->where('subject_type', $subject instanceof Lead ? DealAutomation::SUBJECT_LEAD : DealAutomation::SUBJECT_DEAL)
            ->where('subject_id', $subject->id)
            ->exists();
    }

    /**
     * Claims a short window for this (automation, subject) pair — true the
     * first time it's called within the window, false for any repeat call
     * while the lock is held. Scoped by trigger so deal_created followed by
     * deal_updated within the window both run; only duplicate calls for the
     * same trigger are suppressed.
     */
    protected function claimImmediateRun(Deal|Lead $subject, DealAutomation $automation, ?string $trigger): bool
    {
        return Cache::add($this->immediateRunKey($subject, $automation, $trigger), true, now()->addSeconds(2));
    }

    protected function immediateRunKey(Deal|Lead $subject, DealAutomation $automation, ?string $trigger): string
    {
        $subjectType = $subject instanceof Lead ? DealAutomation::SUBJECT_LEAD : DealAutomation::SUBJECT_DEAL;
        $triggerKey = $trigger ?? 'any';
        // An entry trigger fires once per entry: two different entries reaching one lead within the
        // window are two runs. A repeat of the same entry is still suppressed.
        $entryKey = $subject instanceof Lead ? (LeadEntryContext::triggeringEntryFor($subject)?->ol_entry_uuid ?? '') : '';

        return "deal_automation_run_lock:{$automation->id}:{$subjectType}:{$subject->id}:{$triggerKey}:{$entryKey}";
    }

    /**
     * Execute one pending run: called from the scheduler once run_at is due.
     * Everything is re-validated here because state may have moved on since
     * the trigger fired — the automation may have been deactivated or its
     * conditions may no longer hold; locked deals are skipped like in
     * process(); deleted subjects simply have their row dropped.
     */
    public function runPending(DealAutomationPendingRun $pendingRun): bool
    {
        if (! AutomationV2Feature::enabled()) {
            return true;
        }

        $processingKey = "deal_automation_pending_run:{$pendingRun->id}";
        if (! Cache::add($processingKey, true, now()->addMinutes(10))) {
            Log::info("Skipping pending automation run #{$pendingRun->id}: already being processed.");

            return false;
        }

        try {
            return $this->executePendingRun($pendingRun);
        } finally {
            Cache::forget($processingKey);
        }
    }

    protected function executePendingRun(DealAutomationPendingRun $pendingRun): bool
    {
        $subject = $pendingRun->subject_type === DealAutomation::SUBJECT_LEAD
            ? Lead::find($pendingRun->subject_id)
            : Deal::find($pendingRun->subject_id);

        if (! $subject) {
            Log::info("Dropping pending automation run #{$pendingRun->id}: subject no longer exists");

            return true;
        }

        $automation = $pendingRun->automation;

        if (! $automation || ! $automation->active) {
            Log::info("Skipping pending automation run #{$pendingRun->id}: automation inactive or missing");

            return true;
        }

        // A deal that moved to another pipeline during the wait is no longer in this automation's scope.
        if ($subject instanceof Deal
            && $automation->pipeline_id !== null
            && (int) $automation->pipeline_id !== (int) $subject->lead_pipeline_id) {
            Log::info("Skipping pending automation run #{$pendingRun->id}: Deal {$subject->id} is no longer in the automation's pipeline");

            return true;
        }

        if ($subject instanceof Deal && $this->isExcludedFromAutomations($subject, $pendingRun->trigger ?? $automation->trigger)) {
            Log::info("Skipping pending automation run #{$pendingRun->id}: Deal {$subject->id} is locked or paid");

            return true;
        }

        if (! $this->evaluateConditions($subject, $automation)) {
            Log::info("Conditions no longer met after wait for '{$automation->name}' (ID: {$automation->id}) on {$pendingRun->subject_type} {$pendingRun->subject_id}");

            return true;
        }

        Log::info("Waited automation executing: {$automation->name} (ID: {$automation->id})");

        // run_id is only set when a mid-sequence wait step queued this row —
        // a pre-actions wait starts a fresh execution, so null is correct there.
        return $this->executeActions($subject, $automation, $pendingRun->resume_action_id, $pendingRun->run_id, $pendingRun->trigger);
    }

    /**
     * The configured wait in seconds — 0 means "no wait, run immediately".
     */
    public function automationWaitSeconds(DealAutomation $automation): int
    {
        return $this->computeWaitSeconds($automation->wait_duration_value, $automation->wait_duration_unit);
    }

    /**
     * Shared by the automation-level wait (before any action runs) and a
     * mid-sequence "wait" action step — same unit vocabulary, same rounding.
     */
    protected function computeWaitSeconds(?int $value, ?string $unit): int
    {
        if (! $value || $value < 1) {
            return 0;
        }

        return match ($unit) {
            'minutes' => $value * 60,
            'hours' => $value * 3600,
            default => $value * 86400,
        };
    }

    /**
     * Trigger-specific scope an automation adds on top of its trigger. Today
     * that is the meeting_attended trigger's meeting-type filter: an automation
     * with meeting types selected only runs for a meeting of one of them (a
     * meeting with no type never matches a scoped automation); no selection
     * means every meeting type. Every other automation passes through.
     *
     * @param  array<string, mixed>  $context  Facts about the firing event, e.g. ['meeting_type_id' => 3].
     */
    protected function matchesTriggerScope(DealAutomation $automation, array $context): bool
    {
        if ($automation->trigger === DealAutomation::TRIGGER_LEAD_ENTRY_RECEIVED) {
            return $this->matchesEntryChannelScope($automation, $context);
        }

        $meetingTypeIds = array_map('intval', (array) ($automation->meeting_type_ids ?? []));

        if ($automation->trigger !== DealAutomation::TRIGGER_MEETING_ATTENDED || $meetingTypeIds === []) {
            return true;
        }

        $typeId = $context['meeting_type_id'] ?? null;

        if ($typeId !== null && in_array((int) $typeId, $meetingTypeIds, true)) {
            return true;
        }

        Log::info("Skipping automation '{$automation->name}' (ID: {$automation->id}): meeting type is outside its scope.");

        return false;
    }

    /**
     * A lead_entry_received automation with channels selected only runs for an entry in one of them,
     * or, with descendants on, in a channel below one of them. Matched by channel uuid, so renaming
     * or re-parenting a channel in OL never breaks an automation. No selection means every channel.
     *
     * @param  array<string, mixed>  $context  ['entry' => LeadEntry]
     */
    protected function matchesEntryChannelScope(DealAutomation $automation, array $context): bool
    {
        $scope = array_values(array_filter((array) ($automation->entry_channel_uuids ?? [])));
        if ($scope === []) {
            return true;
        }

        $entry = $context['entry'] ?? null;
        if (! $entry instanceof \App\Models\LeadEntry) {
            return false;
        }

        $includeDescendants = $automation->entry_channel_include_descendants ?? true;
        $candidates = $includeDescendants ? $entry->channelLineage() : [(string) $entry->channel_uuid];

        if (array_intersect($scope, $candidates) !== []) {
            return true;
        }

        Log::info("Skipping automation '{$automation->name}' (ID: {$automation->id}): the entry's channel is outside its scope.");

        return false;
    }

    /**
     * Fetch automations from the database.
     *
     * A null $pipelineId (or a null pipeline_id on the automation row) means
     * "any pipeline" — deal automations are no longer required to be scoped
     * to one pipeline. Lead automations never carry a pipeline_id.
     *
     * @param  string  $subjectType  DealAutomation::SUBJECT_DEAL|SUBJECT_LEAD
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function getAutomations(?int $pipelineId, ?string $trigger, string $subjectType = DealAutomation::SUBJECT_DEAL)
    {
        if (! AutomationV2Feature::enabled() && $subjectType !== DealAutomation::SUBJECT_DEAL) {
            return DealAutomation::query()->whereRaw('0 = 1')->get();
        }

        return DealAutomation::where('active', true)
            ->where('subject_type', $subjectType)
            ->when($subjectType === DealAutomation::SUBJECT_DEAL, function ($query) use ($pipelineId) {
                if (AutomationV2Feature::usesLegacyDealPipelineScope()) {
                    // Legacy exact match, but keep null pipeline_id rows — they
                    // may have been created under v2 as "all pipelines".
                    $query->where(function ($q) use ($pipelineId) {
                        $q->where('pipeline_id', $pipelineId)->orWhereNull('pipeline_id');
                    });
                } else {
                    $query->where(function ($q) use ($pipelineId) {
                        $q->whereNull('pipeline_id')->orWhere('pipeline_id', $pipelineId);
                    });
                }
            })
            ->where(function ($query) use ($trigger) {
                $query->where('trigger', $trigger)
                    ->orWhereNull('trigger');
            })
            ->orderBy('priority', 'desc') // Higher priority runs first
            ->with(['conditions', 'actions.emailTemplate'])
            ->get();
    }

    /**
     * Evaluate all conditions for a given automation.
     */
    protected function evaluateConditions(Deal|Lead $subject, DealAutomation $automation): bool
    {
        if ($automation->conditions->isEmpty()) {
            return true; // No conditions means it always runs if triggered
        }

        $isAny = $automation->condition_logic === DealAutomation::CONDITION_LOGIC_ANY;

        foreach ($automation->conditions as $condition) {
            $fieldValue = $this->fieldResolver->resolve($subject, $condition->field);

            // A financial figure a lead has no assessment for is "unknown", not zero:
            // without this, `available now < 5000` would match every lead never assessed
            // (PHP reads null < 5000 as true). Only `exists` can still answer for it.
            if ($fieldValue === null
                && $condition->operator !== 'exists'
                && FinancialAutomationFields::isFinancialKey((string) $condition->field)) {
                $passed = false;
            } else {
                $passed = $this->conditionEvaluator->evaluate(
                    $fieldValue,
                    $condition,
                    $condition->operator === 'changed' ? $this->fieldChanged($subject, $condition->field) : null
                );
            }

            if ($isAny && $passed) {
                return true; // OR logic: one pass is enough
            }

            if (! $isAny && ! $passed) {
                return false; // AND logic: one failure is enough
            }
        }

        return ! $isAny; // AND: every condition passed. OR: none did.
    }

    /**
     * Whether $field changed on $subject during the save that led to this
     * evaluation. Only answerable for a native column on $subject itself
     * (see FieldResolverService::nativeColumn()) and only within the same
     * in-memory instance that was just saved — a freshly reloaded subject
     * (a waited/date-based run resuming later) has no unsaved changes to
     * report, so this correctly comes back false there rather than guessing.
     * A brand-new record (wasRecentlyCreated) also reads false: nothing
     * "changed" on creation, it was simply set.
     */
    protected function fieldChanged(Deal|Lead $subject, string $field): bool
    {
        if ($subject->wasRecentlyCreated) {
            return false;
        }

        $column = $this->fieldResolver->nativeColumn($subject, $field);

        return $column !== null && (bool) $subject->wasChanged($column);
    }

    /**
     * Execute actions defined in the automation, starting at $resumeFromActionId
     * (inclusive) when resuming a run a "wait" step previously paused — null
     * starts from the first action, matching all pre-existing callers.
     *
     * A "wait" action_type mid-sequence stops execution here and queues a
     * pending run for the next action instead of performing anything itself;
     * the rest of the sequence resumes later via
     * deal-automations:process-pending-runs, same mechanism the automation's
     * own pre-actions wait already uses.
     *
     * @param  string|null  $runId  Continues an execution a wait step paused;
     *                              null starts a new one.
     * @return bool True when the full action list finished; false when a wait
     *              step queued a resume row for later.
     */
    protected function executeActions(Deal|Lead $subject, DealAutomation $automation, ?int $resumeFromActionId = null, ?string $runId = null, ?string $trigger = null): bool
    {
        $this->currentTrigger = $trigger;
        // One id for this whole execution — every step's log row carries it,
        // and a wait step hands it to the pending row so the steps that resume
        // afterwards land in the same run rather than looking like a new one.
        $this->currentRunId = $runId ?: (string) Str::uuid();

        $actions = $automation->actions->sortBy('id')->values();

        $startIndex = 0;
        if ($resumeFromActionId !== null) {
            $found = $actions->search(fn ($a) => $a->id === $resumeFromActionId);
            // Not found means the automation was edited (actions deleted +
            // recreated with new ids) while this subject was mid-wait — fall
            // back to running the current sequence from the top rather than
            // silently dropping the rest. Matches this service's existing
            // philosophy of always operating on current state, never a
            // snapshot (see runPending()'s condition re-check for the same
            // reasoning).
            $startIndex = $found === false ? 0 : $found;
        }

        // Snapshotted before any action runs, not read from $subject after the
        // loop: every performXxx() call above does its own saveQuietly(), and
        // each save() resets Eloquent's wasChanged()/getOriginal() to that
        // save's own delta. An automation with a set_field_value(won) action
        // followed by another action that saves the same subject again (e.g.
        // a second set_field_value, or a stage_transition) would otherwise
        // see wasChanged('outcome_status') already reset to false by that
        // later save, and silently never fire DealWonEvent.
        $wasWonBeforeActions = $subject instanceof Deal
            && $subject->outcome_status === \App\Enums\OutcomeStatus::Won;
        // Don't re-fire for a deal that already went through commission
        // distribution in an earlier run — a *different* concern from
        // is_locked (see ProcessDealWonJob), which lock_deal can set within
        // this very automation without affecting this check at all.
        $wasCommissionLockedBeforeActions = $subject instanceof Deal && (bool) $subject->commission_locked;

        // NOTE: A general rule of thumb should be that actions should save quietly, so that there is no recursive loop
        for ($i = $startIndex; $i < $actions->count(); $i++) {
            $action = $actions[$i];

            if (($action->action_type ?? null) === 'wait') {
                if (! AutomationV2Feature::enabled()) {
                    continue;
                }

                $waitSeconds = $this->computeWaitSeconds($action->wait_duration_value, $action->wait_duration_unit);
                $nextAction = $actions->get($i + 1);

                if ($waitSeconds > 0 && $nextAction) {
                    $this->queueResume($subject, $automation, $nextAction->id, $waitSeconds, $this->currentRunId, $this->currentTrigger);
                    $this->logAction(
                        $subject,
                        $automation,
                        "Waiting {$action->wait_duration_value} {$action->wait_duration_unit} before continuing",
                        DealAutomationLog::STATUS_SUCCESS,
                        'wait',
                    );

                    return false; // remaining actions resume later
                }

                continue; // no wait configured, or nothing left after it — no-op, keep going
            }

            $this->performAction($subject, $action, $automation);
        }

        if (! ($subject instanceof Deal)) {
            return true;
        }

        // After the actions we then emit the necessary events, such as mlm engine DealWonEvent. This is because we save the dealModel quietly to avoid cascades because we do support an array of actions that will cannot afford to trigger the deal observer as this will lead to recursive updates ...
        // MLM: Fire DealWonEvent when outcome_status changes to 'won' — judged
        // against the snapshots taken before any action ran (see above), not
        // against $subject's live wasChanged(), which a later action in this
        // same sequence (another set_field_value, a stage_transition) may
        // have already overwritten.
        if (! $wasWonBeforeActions && $subject->outcome_status === \App\Enums\OutcomeStatus::Won && ! $wasCommissionLockedBeforeActions) {
            $this->fireDealWonEvent($subject);
        }

        return true;
    }

    /**
     * Queue a pending run resuming at $resumeActionId — used when a "wait"
     * action step is hit mid-sequence. updateOrCreate refreshes run_at and
     * resume_action_id when the same subject is already waiting.
     *
     * $runId carries the paused execution across the wait so its remaining
     * steps log under the same run as the ones that already ran.
     */
    protected function queueResume(Deal|Lead $subject, DealAutomation $automation, int $resumeActionId, int $waitSeconds, ?string $runId = null, ?string $trigger = null): void
    {
        try {
            DealAutomationPendingRun::updateOrCreate([
                'deal_automation_id' => $automation->id,
                'subject_type' => $subject instanceof Lead ? DealAutomation::SUBJECT_LEAD : DealAutomation::SUBJECT_DEAL,
                'subject_id' => $subject->id,
            ], [
                'company_id' => $subject->company_id,
                'resume_action_id' => $resumeActionId,
                'run_id' => $runId,
                'trigger' => $trigger,
                'run_at' => now()->addSeconds($waitSeconds),
            ]);
        } catch (\Exception $e) {
            Log::error("Failed to queue automation resume '{$automation->name}' (ID: {$automation->id})", [
                'subject_type' => $subject instanceof Lead ? 'lead' : 'deal',
                'subject_id' => $subject->id,
                'resume_action_id' => $resumeActionId,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fire DealWonEvent when outcome_status is set to won.
     * Triggered by automation setting outcome_status = 'won', not by pipeline stage.
     */
    private function fireDealWonEvent(Deal $deal): void
    {
        try {
            $agent = $deal->leadAgent;

            if ($agent) {
                event(new DealWonEvent($deal, $agent));

                Log::info('DealWonEvent fired', [
                    'deal_id' => $deal->id,
                    'agent_id' => $agent->id,
                ]);
            } else {
                Log::warning('DealWonEvent not fired: no agent assigned', [
                    'deal_id' => $deal->id,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to fire DealWonEvent', [
                'deal_id' => $deal->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Perform a single action on the subject.
     *
     * Supports action types:
     * - stage_transition (default/legacy, deal only): Move deal to target stage/pipeline
     * - set_field_value: Set a field on the deal/lead to a specific value
     * - lock_deal (deal only): Lock the deal and set locked_at timestamp
     * - send_email: Send an email template to the deal's lead / the lead itself
     *
     * @param  \App\Models\DealAutomationAction  $action
     */
    protected function performAction(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $actionType = $action->action_type ?? 'stage_transition';

        if (! AutomationV2Feature::supportsActionType($actionType)) {
            Log::info("Skipping action type '{$actionType}' — automation v2 is disabled.");

            return;
        }

        if ($subject instanceof Lead) {
            match ($actionType) {
                'set_field_value' => $this->performSetFieldValue($subject, $action, $automation),
                'send_email' => $this->performSendEmail($subject, $action, $automation),
                'send_nova_message' => $this->performSendNovaMessage($subject, $action, $automation),
                'create_task' => $this->performCreateTask($subject, $action, $automation),
                'create_note' => $this->performCreateNote($subject, $action, $automation),
                'meta_conversion' => $this->performMetaConversion($subject, $action, $automation),
                'assign_lead_owner' => $this->performAssignLeadOwner($subject, $action, $automation),
                'assign_relationship_manager' => $this->performAssignRelationshipManager($subject, $action, $automation),
                default => Log::warning("Action type '{$actionType}' is not supported for lead automations (Lead ID: {$subject->id})."),
            };

            return;
        }

        match ($actionType) {
            'set_field_value' => $this->performSetFieldValue($subject, $action, $automation),
            'lock_deal' => $this->performLockDeal($subject, $action, $automation),
            'send_email' => $this->performSendEmail($subject, $action, $automation),
            'send_nova_message' => $this->performSendNovaMessage($subject, $action, $automation),
            'create_task' => $this->performCreateTask($subject, $action, $automation),
            'create_note' => $this->performCreateNote($subject, $action, $automation),
            'meta_conversion' => $this->performMetaConversion($subject, $action, $automation),
            default => $this->performStageTransition($subject, $action, $automation),
        };
    }

    /**
     * Perform a stage transition action (legacy behavior, deal only).
     */
    protected function performStageTransition(Deal $deal, $action, ?DealAutomation $automation = null): void
    {
        $targetStageId = $action->target_stage_id;
        $targetPipelineId = $action->target_pipeline_id ?? $deal->lead_pipeline_id;
        $forwardOnly = $action->forward_only;

        $shouldUpdate = true;

        if ($forwardOnly) {
            // If staying in the same pipeline, check stage priority
            if ($targetPipelineId == $deal->lead_pipeline_id) {
                $currentStage = $this->getStage($deal->pipeline_stage_id);
                $targetStage = $this->getStage($targetStageId);

                if ($currentStage && $targetStage) {
                    if ($targetStage->priority <= $currentStage->priority) {
                        $shouldUpdate = false;
                        Log::info("Skipping action for Deal ID: {$deal->id}. Forward only rule prevented move from {$currentStage->name} (Priority: {$currentStage->priority}) to {$targetStage->name} (Priority: {$targetStage->priority}).");
                    }
                }
            }
        }

        if ($shouldUpdate) {
            $originalStageId = $deal->pipeline_stage_id;
            $originalPipelineId = $deal->lead_pipeline_id;
            $changes = [];
            if ($deal->pipeline_stage_id != $targetStageId) {
                $deal->pipeline_stage_id = $targetStageId;
                $changes[] = "Stage changed to ID: {$targetStageId}";
            }

            if ($deal->lead_pipeline_id != $targetPipelineId) {
                $deal->lead_pipeline_id = $targetPipelineId;
                $changes[] = "Pipeline changed to ID: {$targetPipelineId}";
            }

            if (! empty($changes)) {
                // saveQuietly skips DealObserver (deliberately — it stops
                // automations cascading), but the observer is also what stamps
                // the stage dwell clock, so set it here. The crm_event is
                // recorded explicitly below, so that half is already covered.
                if ($originalStageId != $targetStageId) {
                    $deal->stage_entered_at = now();
                }

                $deal->saveQuietly(); // Bypass observer to prevent cascading
                $description = 'Stage transition: '.implode(', ', $changes);
                Log::info("Action executed for Deal ID: {$deal->id}. ".implode(', ', $changes));
                $this->logAction($deal, $automation, $description, DealAutomationLog::STATUS_SUCCESS, 'stage');

                // Record CRM events for automation-driven changes
                if ($originalStageId != $targetStageId) {
                    $fromStage = $this->getStage($originalStageId);
                    $toStage = $this->getStage($targetStageId);

                    $this->recordCrmEvent('deal_stage_changed', $deal, [
                        'generation_type' => 'system_generated',
                        'metadata' => [
                            'from_stage' => $fromStage?->name,
                            'to_stage' => $toStage?->name,
                            'from_stage_id' => $originalStageId,
                            'to_stage_id' => $targetStageId,
                            'automation_id' => $automation?->id,
                            'automation_name' => $automation?->name,
                        ],
                    ]);

                    // Fire win/lost events when automation moves deal to terminal stages
                    if ($toStage && $toStage->slug === 'win') {
                        $this->recordCrmEvent('deal_closed_won', $deal, [
                            'generation_type' => 'system_generated',
                            'metadata' => ['stage_id' => $targetStageId, 'stage_name' => $toStage->name, 'automation_id' => $automation?->id],
                        ]);
                    } elseif ($toStage && $toStage->slug === 'lost') {
                        $this->recordCrmEvent('deal_closed_lost', $deal, [
                            'generation_type' => 'system_generated',
                            'metadata' => ['stage_id' => $targetStageId, 'stage_name' => $toStage->name, 'automation_id' => $automation?->id],
                        ]);
                    }
                }

                if ($originalPipelineId != $targetPipelineId) {
                    $this->recordCrmEvent('deal_pipeline_changed', $deal, [
                        'generation_type' => 'system_generated',
                        'metadata' => [
                            'from_pipeline_id' => $originalPipelineId,
                            'to_pipeline_id' => $targetPipelineId,
                            'automation_id' => $automation?->id,
                            'automation_name' => $automation?->name,
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * Perform a set_field_value action against the deal or lead.
     */
    protected function performSetFieldValue(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $fieldName = $action->field_name;
        $fieldValue = $action->field_value;
        $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";

        if (! $fieldName) {
            Log::warning("SetFieldValue action missing field_name for {$label}");

            return;
        }

        // A lead's categories live in a pivot, not a column — applied through Lead::syncCategories().
        if ($subject instanceof Lead && isset(\App\Services\AutomationFieldCatalog::LEAD_SETTABLE_MULTI_LOOKUPS[$fieldName])) {
            $this->performSetLeadCategories($subject, $fieldName, $fieldValue, $automation);

            return;
        }

        $isAdjustment = $subject instanceof Deal && in_array($fieldName, self::DEAL_ADJUSTMENT_FIELDS, true);

        if ($isAdjustment) {
            // saveQuietly() below skips DealObserver::updating, which is the
            // guard that reverts value-affecting changes on a locked deal — so
            // the lock has to be honoured here. The entry points already skip
            // locked deals, but an earlier lock_deal action in this same run
            // can lock the subject before this action executes.
            if ($subject->isLocked()) {
                $this->logAction($subject, $automation, "Skipped {$fieldName}: deal is locked", DealAutomationLog::STATUS_SKIPPED, 'field');

                return;
            }

            if ($subject->isCommissionLocked()) {
                $this->logAction($subject, $automation, "Skipped {$fieldName}: commission is locked", DealAutomationLog::STATUS_SKIPPED, 'field');

                return;
            }

            if ($fieldName === 'discount_value') {
                // "10%" → percent of the base; "500" → flat amount in the
                // deal's own currency (same pair the value card edits).
                $raw = trim((string) $fieldValue);
                $isPercent = str_ends_with($raw, '%');
                $number = trim($isPercent ? substr($raw, 0, -1) : $raw);
                $valid = is_numeric($number) && (float) $number >= 0 && (! $isPercent || (float) $number <= 100);

                if (! $valid) {
                    $this->skipInvalidAdjustment($subject, $automation, $fieldName, $fieldValue);

                    return;
                }

                $subject->discount_type = $isPercent ? 'percent' : 'fixed';
                $fieldValue = round((float) $number, 2);
            } elseif ($fieldName === 'deduction_amount') {
                if (! is_numeric($fieldValue) || (float) $fieldValue < 0) {
                    $this->skipInvalidAdjustment($subject, $automation, $fieldName, $fieldValue);

                    return;
                }

                $fieldValue = round((float) $fieldValue, 2);
            } else {
                $fieldValue = trim((string) $fieldValue) ?: null;
            }
        }

        $subject->{$fieldName} = $fieldValue;

        if ($isAdjustment) {
            // The deal's stored value is derived from these adjustments, so
            // recompute it alongside — quietly, like the rest of this action.
            $breakdown = app(\App\Services\DealValueResolver::class)->getBreakdown($subject);
            $subject->calculated_value = $breakdown['calculated_value'];
            $subject->value = $breakdown['computed_value'];
        }

        $subject->saveQuietly(); // Bypass observer to prevent cascading

        // A lead's primary category also belongs in its category list (the lead_lead_category pivot).
        if ($fieldName === 'category_id' && $subject instanceof Lead && $subject->category_id) {
            $subject->categories()->syncWithoutDetaching([(int) $subject->category_id]);
        }

        // A later action in this run (e.g. a Nova message to the lead owner) must resolve the new owner,
        // not the one cached on the relation before the change.
        if ($fieldName === 'lead_owner' && $subject instanceof Lead) {
            $subject->unsetRelation('leadOwner');
        }

        // Quiet saves skip the observer's owner hook, so a contact clock waiting for an owner is started here.
        if ($fieldName === 'lead_owner' && $subject instanceof Lead && $subject->wasChanged('lead_owner') && $subject->lead_owner) {
            $sla = app(LeadContactSlaService::class);
            $sla->safely(fn () => $sla->ownerAssigned($subject));
        }

        $description = "Set {$fieldName} = {$fieldValue}";
        Log::info("Action executed for {$label}. {$description}");
        $this->logAction($subject, $automation, $description, DealAutomationLog::STATUS_SUCCESS, 'field');

        // Record CRM event for automation-driven field change
        $this->recordCrmEvent($subject instanceof Lead ? 'lead_updated' : 'deal_updated', $subject, [
            'generation_type' => 'system_generated',
            'metadata' => [
                'field_name' => $fieldName,
                'field_value' => $fieldValue,
                'automation_id' => $automation?->id,
                'automation_name' => $automation?->name,
            ],
        ]);
    }

    /**
     * Set a lead's categories (the `lead_categories` / `lead_categories_add` set-field values: a
     * comma-separated id list). "Add" keeps the categories the lead has and adds to them; "set"
     * replaces them all. The primary category (`leads.category_id`) stays in step through
     * Lead::syncCategories(); on "add" the existing primary is kept first. Categories deleted since
     * the automation was saved are ignored, and a step whose categories are all gone is skipped.
     */
    protected function performSetLeadCategories(Lead $lead, string $fieldName, $fieldValue, ?DealAutomation $automation = null): void
    {
        $ids = \App\Models\LeadCategory::query()
            ->whereKey(\App\Services\AutomationFieldCatalog::parseIdList($fieldValue))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($ids === []) {
            $this->logAction($lead, $automation, "Skipped {$fieldName}: none of the chosen lead categories exist any more", DealAutomationLog::STATUS_SKIPPED, 'field');

            return;
        }

        if ($fieldName === 'lead_categories_add') {
            $current = $lead->categories()->pluck('lead_category.id')->map(fn ($id) => (int) $id)->all();
            $primary = $lead->category_id ? [(int) $lead->category_id] : [];
            $ids = array_values(array_unique(array_merge($primary, $current, $ids)));
        }

        $lead->syncCategories($ids);

        $verb = $fieldName === 'lead_categories_add' ? 'Added lead categories' : 'Set lead categories';
        $description = $verb.' ('.implode(', ', $ids).')';
        Log::info("Action executed for Lead ID: {$lead->id}. {$description}");
        $this->logAction($lead, $automation, $description, DealAutomationLog::STATUS_SUCCESS, 'field');

        $this->recordCrmEvent('lead_updated', $lead, [
            'generation_type' => 'system_generated',
            'metadata' => [
                'field_name' => $fieldName,
                'field_value' => implode(',', $ids),
                'automation_id' => $automation?->id,
                'automation_name' => $automation?->name,
            ],
        ]);
    }

    /**
     * assign_relationship_manager (lead automations): adds a named user as a relationship manager
     * (same access as the owner), per the payload {user_id, can_see_commission}. Commission
     * visibility defaults to off. Skipped when the user is the owner, already an RM, or invalid.
     */
    protected function performAssignRelationshipManager(Lead $lead, $action, ?DealAutomation $automation = null): void
    {
        $config = (array) ($action->payload ?? []);
        $userId = (int) ($config['user_id'] ?? 0);

        $row = $userId > 0
            ? app(\App\Services\LeadRelationshipManagerService::class)->assign(
                $lead,
                $userId,
                \App\Services\LeadRelationshipManagerService::SOURCE_AUTOMATION,
                ! empty($config['can_see_commission']),
                null,
            )
            : null;

        $this->logAction(
            $lead,
            $automation,
            $row ? 'Added relationship manager' : 'Relationship manager not added',
            $row ? DealAutomationLog::STATUS_SUCCESS : DealAutomationLog::STATUS_SKIPPED,
            'owner',
            ['user_id' => $userId ?: null, 'can_see_commission' => ! empty($config['can_see_commission'])],
        );
    }

    /**
     * assign_lead_owner (lead automations): hands the lead to a named user or the next person in a
     * pool, per the action's payload {strategy, user_id, pool_id, when_owned, notify}. Every outcome,
     * including "left alone because it already has an owner", is logged with who and why, so "why does
     * X own this lead?" can always be answered. Needs lead entry routing (crm.lead-entry-routing).
     */
    protected function performAssignLeadOwner(Lead $lead, $action, ?DealAutomation $automation = null): void
    {
        if (! \App\Support\LeadEntryRouting::enabled()) {
            Log::info("Skipping assign_lead_owner for Lead ID: {$lead->id} — lead entry routing is disabled.");

            return;
        }

        $config = (array) ($action->payload ?? []);
        $result = app(LeadAssignmentService::class)->assign($lead, $config);

        $status = $result['outcome'] === LeadAssignmentService::OUTCOME_FAILED
            ? DealAutomationLog::STATUS_FAILED
            : ($result['outcome'] === LeadAssignmentService::OUTCOME_SKIPPED
                ? DealAutomationLog::STATUS_SKIPPED
                : DealAutomationLog::STATUS_SUCCESS);

        $owner = $result['user_id'] ? User::withoutGlobalScopes()->find($result['user_id']) : null;
        $description = match ($result['outcome']) {
            LeadAssignmentService::OUTCOME_ASSIGNED => 'Assigned lead owner: '.($owner?->name ?? "user {$result['user_id']}"),
            LeadAssignmentService::OUTCOME_SKIPPED => 'Lead owner left unchanged',
            default => 'Could not assign a lead owner',
        };

        $this->logAction($lead, $automation, $description, $status, 'owner', [
            'reason' => $result['reason'],
            'strategy' => $config['strategy'] ?? null,
            'pool_id' => $result['pool_id'],
            'user_id' => $result['user_id'],
            'previous_owner_id' => $result['previous_owner_id'],
            'entry_uuid' => LeadEntryContext::triggeringEntryFor($lead)?->ol_entry_uuid,
        ]);

        if ($result['outcome'] !== LeadAssignmentService::OUTCOME_ASSIGNED || ! $owner) {
            return;
        }

        // The assignment is a quiet save (no observer), so the contact clock is told here.
        app(LeadContactSlaService::class)->safely(fn () => app(LeadContactSlaService::class)->ownerAssigned($lead));

        $this->recordCrmEvent('lead_updated', $lead, [
            'generation_type' => 'system_generated',
            'metadata' => [
                'field_name' => 'lead_owner',
                'field_value' => $result['user_id'],
                'previous_owner_id' => $result['previous_owner_id'],
                'automation_id' => $automation?->id,
                'automation_name' => $automation?->name,
                'reason' => $result['reason'],
            ],
        ]);

        if (! empty($config['notify'])) {
            DB::afterCommit(function () use ($owner, $lead) {
                try {
                    \Illuminate\Support\Facades\Notification::send($owner, new \App\Notifications\LeadOwnerAssigned($lead));
                } catch (\Throwable $e) {
                    Log::error('Failed to notify the new lead owner after automation assignment', [
                        'lead_id' => $lead->id,
                        'owner_id' => $owner->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
        }
    }

    /**
     * An out-of-range or non-numeric adjustment is skipped, never applied as
     * "empty" — that would silently wipe the deal's existing discount/deduction.
     */
    private function skipInvalidAdjustment(Deal $deal, ?DealAutomation $automation, string $fieldName, mixed $value): void
    {
        $shown = is_scalar($value) ? (string) $value : '';
        Log::warning("SetFieldValue skipped invalid {$fieldName} '{$shown}' for Deal ID: {$deal->id}");
        $this->logAction($deal, $automation, "Skipped {$fieldName}: invalid value '{$shown}'", DealAutomationLog::STATUS_SKIPPED, 'field');
    }

    /**
     * Perform a lock_deal action (deal only).
     */
    protected function performLockDeal(Deal $deal, $action, ?DealAutomation $automation = null): void
    {
        $deal->is_locked = true;
        $deal->locked_at = now();
        $deal->saveQuietly(); // Bypass observer to prevent cascading

        $description = 'Deal locked';
        Log::info("Action executed for Deal ID: {$deal->id}. {$description}");
        $this->logAction($deal, $automation, $description, DealAutomationLog::STATUS_SUCCESS, 'lock');

        // Record CRM event for automation-driven deal lock
        $this->recordCrmEvent('deal_updated', $deal, [
            'generation_type' => 'system_generated',
            'status' => 'completed',
            'metadata' => [
                'action' => 'deal_locked',
                'automation_id' => $automation?->id,
                'automation_name' => $automation?->name,
            ],
        ]);
    }

    /**
     * Perform a send_email action: resolve every recipient the action's
     * checkboxes target (client/agent/watchers/participants/team/lead owner/
     * referring agent/specific users/custom addresses — any combination),
     * render the linked template's subject/body once, then email each
     * resolved address individually (never exposing one recipient to another).
     */
    protected function performSendEmail(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $template = $action->emailTemplate;
        $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";

        if (! $template) {
            Log::warning("SendEmail action missing email template for {$label}");
            $this->logAction($subject, $automation, 'Email skipped: template not found', DealAutomationLog::STATUS_SKIPPED, 'email');

            return;
        }

        $recipients = $this->resolveEmailRecipients($subject, $action);

        if (empty($recipients)) {
            Log::warning("SendEmail action skipped for {$label}. No recipients resolved.");
            $this->logAction($subject, $automation, 'Email skipped: no recipients resolved', DealAutomationLog::STATUS_SKIPPED, 'email');
            $this->recordAutomationOutcomeEvent($subject, $automation, false, [
                'action' => 'automation_email_failed',
                'comment' => 'Automation email skipped: no recipients resolved',
            ]);

            return;
        }

        $variableMap = $template->variableMappingConfig();

        $subjectLine = $this->renderTemplateText($subject, $template->subject, $variableMap);
        $body = $this->renderTemplateText($subject, $template->body, $variableMap);
        $preheaderText = $this->renderPlainTemplateText($subject, $template->preheader, $variableMap);

        $plunkTemplateId = $template->plunk_template_id;
        $plunkVariables = [];
        if (! empty($plunkTemplateId)) {
            // Explicit mappings always ship as Plunk variables — even ones never
            // referenced in Subject/Body, since the Plunk template body lives in
            // Plunk's dashboard and isn't visible here.
            $plunkVariables = $this->buildPlunkVariables($subject, [$template->subject, $template->body, $template->preheader], $variableMap);
            foreach (array_keys($variableMap) as $variable) {
                if (! array_key_exists($variable, $plunkVariables)) {
                    $plunkVariables[$variable] = $this->resolveTagValue($subject, $variable, $variableMap);
                }
            }
            $plunkVariables['subject'] = $subjectLine;
            $plunkVariables['body'] = $body;
            $plunkVariables['preheader'] = $preheaderText;
            $plunkVariables['appName'] = config('app.name');
            $plunkVariables['currentYear'] = (string) date('Y');
        }

        $sent = [];
        $failed = [];
        // One entry per recipient describing which mail system actually
        // delivered it (UNS/Plunk or the PHP SMTP mailer) and what that
        // system answered — stored on the log row so a failure can be
        // diagnosed from Run History without server log access.
        $deliveries = [];

        foreach ($recipients as $recipient) {
            $correlationId = (string) Str::uuid();

            $deliveryContext = [
                'source' => 'deal_automation',
                'correlation_id' => $correlationId,
                'company_id' => $subject->company_id,
                'automation_id' => $automation?->id,
                'automation_name' => $automation?->name,
                'deal_id' => $subject instanceof Deal ? $subject->id : null,
                'lead_id' => $subject instanceof Lead ? $subject->id : null,
                'template_id' => $template->id,
                'template_name' => $template->name,
            ];

            try {
                Mail::to($recipient)->send(new DealAutomationTemplateEmail($subjectLine, $body, $preheaderText, $plunkTemplateId, $plunkVariables, $deliveryContext));
                $sent[] = $recipient;
                $deliveries[] = $this->describeDelivery($recipient, $correlationId, null);
            } catch (\Exception $e) {
                $failed[$recipient] = $e->getMessage();
                $deliveries[] = $this->describeDelivery($recipient, $correlationId, $e->getMessage());
                Log::error("Failed to send automation email to {$recipient} for {$label}", [
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        $descriptionParts = [];
        if (! empty($sent)) {
            $descriptionParts[] = (! empty($plunkTemplateId) ? "via Plunk ({$plunkTemplateId}) " : '').'to: '.implode(', ', $sent);
        }
        if (! empty($failed)) {
            $descriptionParts[] = 'failed: '.implode(', ', array_keys($failed));
        }
        $description = "Email using template \"{$template->name}\" — ".implode('; ', $descriptionParts);

        Log::info("Action executed for {$label}. {$description}");
        $this->logAction($subject, $automation, $description, empty($failed) ? DealAutomationLog::STATUS_SUCCESS : DealAutomationLog::STATUS_FAILED, 'email', [
            'template_id' => $template->id,
            'template_name' => $template->name,
            'plunk_template_id' => $plunkTemplateId,
            'subject' => $subjectLine,
            'deliveries' => $deliveries,
        ]);

        $this->recordAutomationOutcomeEvent($subject, $automation, ! empty($sent), [
            'action' => empty($failed) ? 'automation_email_sent' : 'automation_email_partial_failure',
            'comment' => $description,
            'template_id' => $template->id,
            'template_name' => $template->name,
            'sent_to' => $sent,
            'failed_for' => array_keys($failed),
        ]);
    }

    /**
     * Perform a send_nova_message action: resolve internal Zoho Cliq recipients
     * (deal owner/agent, lead owner, watchers, participants, deal team, specific
     * users, custom emails — any combination), interpolate {{merge_tags}} in the
     * optional card title and message body, and dispatch synchronously via UNS
     * (/v1/nova/send-sync).
     */
    protected function performSendNovaMessage(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";
        $resolved = $this->resolveNovaRecipients($subject, $action);
        $recipients = $resolved['allowed'];
        $skippedRecipients = $resolved['skipped'];

        if (empty($recipients)) {
            $reason = empty($skippedRecipients)
                ? 'Nova message skipped: no recipients resolved'
                : 'Nova message skipped: no @'.AutomationFieldCatalog::NOVA_ALLOWED_EMAIL_DOMAIN.' recipients resolved (skipped: '.implode(', ', $skippedRecipients).')';
            Log::warning("SendNovaMessage action skipped for {$label}. {$reason}");
            $this->logAction($subject, $automation, $reason, DealAutomationLog::STATUS_SKIPPED, 'nova', empty($skippedRecipients) ? null : [
                'skipped_recipients' => $skippedRecipients,
            ]);
            $this->recordAutomationOutcomeEvent($subject, $automation, false, [
                'action' => 'automation_nova_failed',
                'comment' => $reason,
                'skipped_recipients' => $skippedRecipients,
            ]);

            return;
        }

        $title = trim($this->renderPlainTemplateText($subject, $action->title));
        $message = trim($this->renderPlainTemplateText($subject, $action->content));

        if ($message === '') {
            Log::warning("SendNovaMessage action skipped for {$label}. Message content is empty.");
            $this->logAction($subject, $automation, 'Nova message skipped: message content is empty', DealAutomationLog::STATUS_SKIPPED, 'nova');
            $this->recordAutomationOutcomeEvent($subject, $automation, false, [
                'action' => 'automation_nova_failed',
                'comment' => 'Automation Nova message skipped: message content is empty',
            ]);

            return;
        }

        if (mb_strlen($message) > 5000) {
            $message = mb_substr($message, 0, 5000);
        }

        $event = $subject instanceof Lead ? 'CRM_LEAD_AUTOMATION_NOVA' : 'CRM_DEAL_AUTOMATION_NOVA';
        $result = app(UnsClient::class)->sendNovaSync(
            $recipients,
            $message,
            $title !== '' ? $title : null,
            $event
        );

        $success = (bool) ($result['success'] ?? false);
        $recipientSummary = implode(', ', $recipients);
        $titlePrefix = $title !== '' ? "\"{$title}\" " : '';
        $skippedSuffix = ! empty($skippedRecipients)
            ? ' (skipped non-@'.AutomationFieldCatalog::NOVA_ALLOWED_EMAIL_DOMAIN.': '.implode(', ', $skippedRecipients).')'
            : '';
        $description = $success
            ? "Nova message {$titlePrefix}sent to: {$recipientSummary}{$skippedSuffix}"
            : "Nova message {$titlePrefix}failed for {$recipientSummary}: ".($result['error'] ?? 'unknown error').$skippedSuffix;

        Log::info("Action executed for {$label}. {$description}");
        $this->logAction(
            $subject,
            $automation,
            $description,
            $success ? DealAutomationLog::STATUS_SUCCESS : DealAutomationLog::STATUS_FAILED,
            'nova',
            [
                'title' => $title !== '' ? $title : null,
                'message' => $message,
                'recipients' => $recipients,
                'skipped_recipients' => $skippedRecipients,
                'message_id' => $result['message_id'] ?? null,
                'response_status' => $result['status'] ?? null,
                'response_body' => $result['body'] ?? null,
                'error' => $result['error'] ?? null,
            ]
        );

        $this->recordAutomationOutcomeEvent($subject, $automation, $success, [
            'action' => $success ? 'automation_nova_sent' : 'automation_nova_failed',
            'comment' => $description,
            'sent_to' => $success ? $recipients : [],
            'failed_for' => $success ? [] : $recipients,
            'skipped_recipients' => $skippedRecipients,
            'message_id' => $result['message_id'] ?? null,
        ]);
    }

    /**
     * Resolve a send_nova_message action's recipients into allowed @hibarr.de
     * addresses and skipped non-@hibarr.de addresses so we never attempt to send
     * a Nova message to users without an @hibarr.de email. Defaults to the record's
     * owner (lead_owner for leads, deal_agent for deals) when recipient_types
     * isn't set, and ignores 'client'.
     *
     * @return array{allowed: string[], skipped: string[]}
     */
    protected function resolveNovaRecipients(Deal|Lead $subject, $action): array
    {
        $defaultType = $subject instanceof Lead ? 'lead_owner' : 'deal_agent';
        $types = ! empty($action->recipient_types) ? (array) $action->recipient_types : [$defaultType];
        $candidates = [];

        foreach ($types as $type) {
            match ($type) {
                'deal_agent' => $subject instanceof Deal
                    ? $this->pushEmail($candidates, $subject->loadMissing('leadAgent.user')->leadAgent?->user?->email)
                    : null,
                'deal_watchers' => $subject instanceof Deal
                    ? $this->pushEmails($candidates, $subject->loadMissing('dealWatchers')->dealWatchers->pluck('email')->all())
                    : null,
                'deal_participants' => $subject instanceof Deal
                    ? $this->pushEmails($candidates, $subject->loadMissing('dealParticipants')->dealParticipants->pluck('email')->all())
                    : null,
                'deal_team' => $subject instanceof Deal
                    ? $this->pushEmails($candidates, $this->resolveDealTeamEmails($subject))
                    : null,
                'lead_owner' => $this->pushEmail($candidates, $this->resolveLeadFor($subject)?->leadOwner?->email),
                'referred_by_agent' => $this->pushEmail($candidates, $this->resolveLeadFor($subject)?->referredByAgent?->user?->email),
                'specific_user' => $this->pushEmails($candidates, User::whereIn('id', $action->recipient_user_ids ?? [])->pluck('email')->all()),
                'custom_email' => $this->pushEmails($candidates, $this->parseCustomEmails($action->recipient_emails)),
                default => null,
            };
        }

        $allowed = [];
        $skipped = [];

        foreach ($candidates as $email) {
            $cleaned = strtolower(trim($email));
            if ($cleaned === '') {
                continue;
            }

            if (AutomationFieldCatalog::isAllowedNovaEmail($cleaned)) {
                $allowed[] = $cleaned;
            } else {
                $skipped[] = $cleaned;
            }
        }

        return [
            'allowed' => array_values(array_unique($allowed)),
            'skipped' => array_values(array_unique($skipped)),
        ];
    }

    /**
     * Turn one recipient's send into the diagnostic record kept on the
     * automation log: which system delivered it, whether UNS was tried first,
     * and whatever that system (or the thrown exception) said about it.
     *
     * The outcome comes from MailDeliveryRecorder, which UnsRoutingTransport
     * fills in during the synchronous Mail::send() above. If it's missing —
     * e.g. a mail driver that never reaches the transport, like the array
     * driver in tests — the record degrades to 'unknown'/'unconfirmed' rather
     * than claiming a delivery nothing actually confirmed.
     *
     * @return array<string, mixed>
     */
    protected function describeDelivery(string $recipient, string $correlationId, ?string $exceptionMessage): array
    {
        $outcome = $this->mailDeliveryRecorder->pull($correlationId);

        return [
            'recipient' => $recipient,
            // Ties this line to its email_delivery_logs row.
            'correlation_id' => $correlationId,
            'status' => $exceptionMessage !== null
                ? EmailDeliveryLog::STATUS_FAILED
                : ($outcome['status'] ?? EmailDeliveryLog::STATUS_UNCONFIRMED),
            'system' => $outcome['system'] ?? 'unknown',
            'uns_attempted' => (bool) ($outcome['uns_attempted'] ?? false),
            'response_status' => $outcome['response_status'] ?? null,
            'response_body' => $outcome['response_body'] ?? null,
            'fallback_reason' => $outcome['fallback_reason'] ?? null,
            'error' => $exceptionMessage ?? ($outcome['error'] ?? null),
        ];
    }

    /**
     * Resolve a send_email action's checkbox selections into a deduplicated
     * list of email addresses. Falls back to ['client'] when recipient_types
     * isn't set, so send_email actions created before this feature keep
     * their original "email the lead" behavior unchanged.
     *
     * @return string[]
     */
    protected function resolveEmailRecipients(Deal|Lead $subject, $action): array
    {
        $types = $action->recipient_types ?: ['client'];
        $emails = [];

        foreach ($types as $type) {
            match ($type) {
                'client' => $this->pushEmail($emails, $this->resolveLeadFor($subject)?->client_email),
                'deal_agent' => $subject instanceof Deal
                    ? $this->pushEmail($emails, $subject->loadMissing('leadAgent.user')->leadAgent?->user?->email)
                    : null,
                'deal_watchers' => $subject instanceof Deal
                    ? $this->pushEmails($emails, $subject->loadMissing('dealWatchers')->dealWatchers->pluck('email')->all())
                    : null,
                'deal_participants' => $subject instanceof Deal
                    ? $this->pushEmails($emails, $subject->loadMissing('dealParticipants')->dealParticipants->pluck('email')->all())
                    : null,
                'deal_team' => $subject instanceof Deal
                    ? $this->pushEmails($emails, $this->resolveDealTeamEmails($subject))
                    : null,
                'lead_owner' => $this->pushEmail($emails, $this->resolveLeadFor($subject)?->leadOwner?->email),
                'referred_by_agent' => $this->pushEmail($emails, $this->resolveLeadFor($subject)?->referredByAgent?->user?->email),
                'specific_user' => $this->pushEmails($emails, User::whereIn('id', $action->recipient_user_ids ?? [])->pluck('email')->all()),
                'custom_email' => $this->pushEmails($emails, $this->parseCustomEmails($action->recipient_emails)),
                default => null,
            };
        }

        return array_values(array_unique($emails));
    }

    /**
     * "Deal Team" — this codebase's own documented convention for full
     * read/write deal access is agent + participants (see Deal::dealParticipants()
     * vs the view-only dealWatchers()); there's no separate "team" model.
     *
     * @return string[]
     */
    protected function resolveDealTeamEmails(Deal $deal): array
    {
        $deal->loadMissing(['leadAgent.user', 'dealParticipants']);

        $emails = [];
        $this->pushEmail($emails, $deal->leadAgent?->user?->email);
        $this->pushEmails($emails, $deal->dealParticipants->pluck('email')->all());

        return $emails;
    }

    /**
     * The Lead behind this automation's subject — itself for a lead-subject
     * automation, or the deal's linked contact for a deal-subject one.
     */
    protected function resolveLeadFor(Deal|Lead $subject): ?Lead
    {
        if ($subject instanceof Lead) {
            return $subject;
        }

        return $subject->loadMissing('contact')->contact;
    }

    /**
     * Split a free-typed recipient_emails string on commas/semicolons/newlines
     * and keep only tokens that pass FILTER_VALIDATE_EMAIL — malformed entries
     * are silently dropped rather than blocking the whole action.
     *
     * @return string[]
     */
    protected function parseCustomEmails(?string $raw): array
    {
        if (empty($raw)) {
            return [];
        }

        $tokens = preg_split('/[,;\r\n]+/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $tokens), fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    }

    /**
     * @param  string[]  $emails
     */
    protected function pushEmail(array &$emails, ?string $email): void
    {
        if (! empty($email)) {
            $emails[] = $email;
        }
    }

    /**
     * @param  string[]  $emails
     * @param  array<int, string|null>  $newEmails
     */
    protected function pushEmails(array &$emails, array $newEmails): void
    {
        foreach ($newEmails as $email) {
            $this->pushEmail($emails, $email);
        }
    }

    /**
     * Perform a create_task action: create a task on the deal/lead, assigned
     * to either a specific user or "the lead owner" (resolved at execution
     * time), attributed to a resolved "assigner" as its added_by/created_by.
     */
    protected function performCreateTask(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";

        $title = $this->renderPlainTemplateText($subject, $action->title) ?: 'Automated Task';
        $description = $this->renderPlainTemplateText($subject, $action->content);

        $assigneeUserId = $this->resolveAutomationUserId($subject, $action->assignee_type, $action->assignee_user_id);
        $assignerUserId = $this->resolveAutomationUserId($subject, $action->assigner_type, $action->assigner_user_id);
        $assigner = $assignerUserId ? User::find($assignerUserId) : null;

        $dueDate = $this->resolveTaskDueDate($action);

        try {
            $task = app(\App\Services\TaskService::class)->createTask([
                'heading' => $title,
                'description' => $description,
                'user_ids' => $assigneeUserId ? [$assigneeUserId] : [],
                'taskable_type' => $subject instanceof Lead ? 'lead' : 'deal',
                'taskable_id' => $subject->id,
                'due_date' => $dueDate,
            ], $assigner);

            $task->integration_origin = IntegrationOrigin::SYSTEM->value;
            $task->save();

            $description2 = "Task created: \"{$title}\"".($assigneeUserId ? " (assigned to user #{$assigneeUserId})" : '');
            Log::info("Action executed for {$label}. {$description2}");
            $this->logAction($subject, $automation, $description2, DealAutomationLog::STATUS_SUCCESS, 'task');

            // No success CRM event recorded here on purpose — TaskService::createTask()
            // already records its own "Task added" event as a side effect of the
            // creation itself (recordTaskCreated()/'task_added' metadata), and this
            // runs on a real (non-quiet) save so that event fires normally. Adding
            // a second "Task created by automation" event here duplicated every
            // automation-created task in the CRM timeline.
        } catch (\Exception $e) {
            Log::error("Failed to create automation task for {$label}", [
                'exception' => $e->getMessage(),
            ]);
            $this->logAction($subject, $automation, "Task creation failed: {$e->getMessage()}", DealAutomationLog::STATUS_FAILED, 'task');

            $this->recordAutomationOutcomeEvent($subject, $automation, false, [
                'action' => 'automation_task_creation_failed',
                'comment' => "Automation failed to create task: {$e->getMessage()}",
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Compute a create_task action's due date from its configured delta +
     * optional time-of-day override. The delta is measured from now — the
     * moment the automation actually creates the task — not from the
     * triggering deal/lead's own created_at. Returns null (no due date,
     * matching the pre-existing default behavior) when no delta is set.
     *
     * Formatted per company()->date_format/time_format since that's the
     * string format TaskService::createTask() parses 'due_date' with.
     */
    protected function resolveTaskDueDate($action): ?string
    {
        if ($action->due_date_delta_value === null) {
            return null;
        }

        $due = match ($action->due_date_delta_unit ?? 'days') {
            'minutes' => now()->addMinutes($action->due_date_delta_value),
            'hours' => now()->addHours($action->due_date_delta_value),
            default => now()->addDays($action->due_date_delta_value),
        };

        if (! empty($action->due_time)) {
            $time = \Carbon\Carbon::parse($action->due_time);
            $due->setTime($time->hour, $time->minute, $time->second);
        }

        return $due->format(
            (company()?->date_format ?? 'Y-m-d').' '.(company()?->time_format ?? 'H:i')
        );
    }

    /**
     * Perform a create_note action: create a note on the deal/lead, attributed
     * to a resolved "assigner" as its added_by.
     */
    protected function performCreateNote(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";

        $title = $this->renderPlainTemplateText($subject, $action->title);
        $details = $this->renderPlainTemplateText($subject, $action->content);

        if (empty($details)) {
            Log::warning("CreateNote action missing content for {$label}");
            $this->logAction($subject, $automation, 'Note skipped: no content', DealAutomationLog::STATUS_SKIPPED, 'note');

            return;
        }

        $authorUserId = $this->resolveAutomationUserId($subject, $action->assigner_type, $action->assigner_user_id);

        try {
            if ($subject instanceof Lead) {
                $note = new LeadNote;
                $note->lead_id = $subject->id;
            } else {
                $note = new DealNote;
                $note->deal_id = $subject->id;
            }

            $note->title = $title !== '' ? $title : null;
            $note->details = $details;
            $note->added_by = $authorUserId;
            $note->integration_origin = IntegrationOrigin::SYSTEM->value;
            $note->save();

            $description = 'Note created'.($title !== '' ? ": \"{$title}\"" : '');
            Log::info("Action executed for {$label}. {$description}");
            $this->logAction($subject, $automation, $description, DealAutomationLog::STATUS_SUCCESS, 'note');

            // Deal notes get a "Note added" CRM event for free from
            // DealNoteObserver::created() as a side effect of this (non-quiet)
            // save — but ONLY when it's not running in console and a user()
            // is present (its own gate: `if (!isRunningInConsoleOrSeeding())
            // { if (user()) {...} }`). That's true for an immediate automation
            // firing inside a real web request, but NOT for one resumed by
            // deal-automations:process-pending-runs / process-date-triggers
            // (both run via artisan, i.e. console) — so this only skips the
            // redundant event when we know the observer's will actually fire;
            // otherwise it's the only thing that logs the note at all.
            // LeadNoteObserver has no CRM-event equivalent in any context (it
            // only sends notifications), so lead notes always need this event.
            $dealObserverWillLogIt = $subject instanceof Deal && ! isRunningInConsoleOrSeeding() && user();

            if ($subject instanceof Lead || ! $dealObserverWillLogIt) {
                $this->recordAutomationOutcomeEvent($subject, $automation, true, [
                    'action' => 'automation_note_created',
                    'comment' => 'Note added by automation: '.($title !== '' ? $title : 'Untitled'),
                    'note_id' => $note->id,
                    'note_title' => $note->title,
                ], $subject instanceof Lead ? 'lead_note_added' : 'deal_note_added');
            }
        } catch (\Exception $e) {
            Log::error("Failed to create automation note for {$label}", [
                'exception' => $e->getMessage(),
            ]);
            $this->logAction($subject, $automation, "Note creation failed: {$e->getMessage()}", DealAutomationLog::STATUS_FAILED, 'note');

            $this->recordAutomationOutcomeEvent($subject, $automation, false, [
                'action' => 'automation_note_creation_failed',
                'comment' => "Automation failed to create note: {$e->getMessage()}",
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Perform a meta_conversion action: send a Meta (Facebook) Conversions
     * API event for the deal/lead. Event name supports merge tags (e.g. a
     * lead field), value is optional and defaults to 0. Sending happens
     * inline (synchronously, no queue) but deferred via DB::afterCommit() so
     * it never fires while an enclosing transaction could still roll back;
     * the outcome is logged from Meta's *actual* response rather than
     * recorded as success the moment it's dispatched — MetaConversionsService
     * still fails soft (returns false, never throws) so a misconfigured/
     * rejected Meta account can't break the rest of the automation's actions.
     */
    protected function performMetaConversion(Deal|Lead $subject, $action, ?DealAutomation $automation = null): void
    {
        $label = $subject instanceof Lead ? "Lead ID: {$subject->id}" : "Deal ID: {$subject->id}";

        $eventName = $this->renderPlainTemplateText($subject, $action->meta_event_name);

        if ($eventName === '') {
            Log::warning("MetaConversion action missing event name for {$label}");
            $this->logAction($subject, $automation, 'Meta Conversion skipped: no event name', DealAutomationLog::STATUS_SKIPPED, 'meta');

            return;
        }

        $value = $this->resolveMetaEventValue($subject, $action);

        DB::afterCommit(function () use ($subject, $eventName, $value, $automation, $label) {
            $result = app(MetaConversionsService::class)->send($eventName, $value, $subject);
            $success = (bool) ($result['success'] ?? false);

            $description = $success
                ? "Meta Conversion event \"{$eventName}\" accepted by Meta".(isset($result['status_code']) ? " (HTTP {$result['status_code']})" : '')
                : "Meta Conversion event \"{$eventName}\" failed: ".($result['error'] ?? 'unknown error');

            Log::info("Action executed for {$label}. {$description}");
            $this->logAction($subject, $automation, $description, $success ? DealAutomationLog::STATUS_SUCCESS : DealAutomationLog::STATUS_FAILED, 'meta', [
                'stage' => 'delivery',
                'event_name' => $eventName,
                'value' => $value,
                'meta' => $result,
            ]);

            $this->recordAutomationOutcomeEvent($subject, $automation, $success, [
                'action' => $success ? 'automation_meta_conversion_sent' : 'automation_meta_conversion_failed',
                'comment' => $success
                    ? "Meta Conversion event sent by automation: {$eventName}"
                    : "Meta Conversion event failed: {$eventName} (".($result['error'] ?? 'unknown error').')',
                'meta_event_name' => $eventName,
                'meta_event_value' => $value,
            ]);
        });
    }

    /**
     * The conversion value for a meta_conversion action: the action's fixed
     * meta_event_value, or — when the action is set to "deal value" and the
     * subject is a deal with a value — that deal's value as of right now (so a
     * Purchase carries what was actually sold). A lead subject, or a deal with
     * no value, falls back to the fixed value rather than sending nothing.
     */
    protected function resolveMetaEventValue(Deal|Lead $subject, $action): float
    {
        $fixed = (float) ($action->meta_event_value ?? 0);

        if (($action->meta_event_value_source ?? null) !== DealAutomationAction::META_VALUE_SOURCE_DEAL_VALUE) {
            return $fixed;
        }

        if ($subject instanceof Deal && $subject->value !== null && (float) $subject->value > 0) {
            return (float) $subject->value;
        }

        Log::warning('MetaConversion set to deal value but the subject has none; using the fixed value', [
            'subject' => $subject instanceof Deal ? "deal:{$subject->id}" : "lead:{$subject->id}",
            'fixed_value' => $fixed,
        ]);

        return $fixed;
    }

    /**
     * Resolve who a create_task/create_note action's assignee/assigner should
     * be: a specific configured user, or the lead's owner (hopping through
     * Deal->contact for a deal-subject automation). Falls back to the first
     * company admin so task/note creation never fails for lack of an actor.
     */
    protected function resolveAutomationUserId(Deal|Lead $subject, ?string $type, ?int $specificUserId): ?int
    {
        if ($type === 'specific_user' && $specificUserId) {
            return $specificUserId;
        }

        if ($type === 'lead_owner') {
            $lead = $subject instanceof Lead ? $subject : ($subject->relationLoaded('contact') ? $subject->contact : $subject->load('contact')->contact);

            if ($lead?->lead_owner) {
                return (int) $lead->lead_owner;
            }
        }

        $admin = User::allAdmins($subject->company_id)->first();

        return $admin?->id;
    }

    /**
     * Record a create_task/create_note outcome (success or failure) to the
     * CRM event timeline for the deal/lead, so it shows up in its activity
     * feed alongside manually-created records — not just the automation log.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function recordAutomationOutcomeEvent(Deal|Lead $subject, ?DealAutomation $automation, bool $success, array $metadata, ?string $successSlug = null): void
    {
        $slug = $success && $successSlug ? $successSlug : ($subject instanceof Lead ? 'lead_updated' : 'deal_updated');

        $this->recordCrmEvent($slug, $subject, [
            'generation_type' => 'system_generated',
            'status' => $success ? 'completed' : 'error_occurred',
            'metadata' => array_merge($metadata, [
                'automation_id' => $automation?->id,
                'automation_name' => $automation?->name,
            ]),
        ]);
    }

    /**
     * Same merge-tag substitution as renderTemplateText(), but unescaped —
     * for task/note titles and content, which aren't rendered as HTML.
     */
    protected function renderPlainTemplateText(Deal|Lead $subject, ?string $text, array $variableMap = []): string
    {
        // Not empty(): the string "0" is real content and must render as such.
        if ($text === null || $text === '') {
            return '';
        }

        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function ($matches) use ($subject, $variableMap) {
            return $this->resolveTagValue($subject, $matches[1], $variableMap);
        }, $text);
    }

    /**
     * Resolve every {{tag}} referenced in the given texts into a flat
     * name => value map for Plunk template variables (unescaped — these
     * are JSON payload values, not HTML, unlike renderTemplateText()).
     *
     * @param  string[]  $texts
     * @param  array<string, array<string, mixed>>  $variableMap  EmailTemplate::variableMappingConfig()
     * @return array<string, string>
     */
    protected function buildPlunkVariables(Deal|Lead $subject, array $texts, array $variableMap = []): array
    {
        $variables = [];

        foreach ($texts as $text) {
            if (empty($text)) {
                continue;
            }

            preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches);

            foreach ($matches[1] as $tag) {
                if (array_key_exists($tag, $variables)) {
                    continue;
                }

                $variables[$tag] = $this->resolveTagValue($subject, $tag, $variableMap);
            }
        }

        return $variables;
    }

    /**
     * Replace {{tag}} merge tags with resolved values. A tag first checks
     * $variableMap (EmailTemplate::variableMappingConfig() — an explicit
     * "variable name" => field-or-CTA-URL mapping the user configured), then
     * falls back to treating the tag itself as a field key, resolved via
     * FieldResolverService (the same resolver/field keys automation conditions
     * use). Resolved values are HTML-escaped since they may contain
     * user-entered data; the surrounding template markup is left untouched.
     *
     * @param  array<string, array<string, mixed>>  $variableMap
     */
    protected function renderTemplateText(Deal|Lead $subject, ?string $text, array $variableMap = []): string
    {
        if (empty($text)) {
            return '';
        }

        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function ($matches) use ($subject, $variableMap) {
            return e($this->resolveTagValue($subject, $matches[1], $variableMap));
        }, $text);
    }

    /**
     * Resolve one {{tag}} to a string value. $variableMap[$tag] wins if
     * present — either a 'field' mapping (resolved via FieldResolverService)
     * or a 'cta_url' mapping (resolved via resolveCtaUrl()) — else $tag is
     * resolved as a field key directly.
     *
     * @param  array<string, array<string, mixed>>  $variableMap
     */
    protected function resolveTagValue(Deal|Lead $subject, string $tag, array $variableMap): string
    {
        $mapping = $variableMap[$tag] ?? null;

        if (is_array($mapping) && ($mapping['type'] ?? 'field') === 'cta_url') {
            return $this->resolveCtaUrl($subject, $mapping) ?? '';
        }

        $fieldKey = is_array($mapping) ? ($mapping['field'] ?? $tag) : $tag;

        // Outbound gate. Every merge tag in the system funnels through here —
        // email bodies/subjects, Plunk variables, CTA URLs, task/note text,
        // Meta event names — so blocking here covers a hand-typed tag and a
        // directly-POSTed variable mapping too, not just what the pickers
        // offer. See AutomationFieldCatalog::LEAD_MARKETING_CONDITION_ONLY_FIELDS.
        if (AutomationFieldCatalog::isOutboundBlockedField($fieldKey)) {
            Log::warning('[DealAutomationService] Blocked a merge tag resolving to a condition-only field (marketing identifier or lead financial figure).', [
                'tag' => $tag,
                'field' => $fieldKey,
                'subject_type' => $subject instanceof Lead ? 'lead' : 'deal',
                'subject_id' => $subject->id,
            ]);

            return '';
        }

        $value = $this->fieldResolver->resolve($subject, $fieldKey);

        if ($value instanceof \Carbon\Carbon) {
            $value = $value->toDateTimeString();
        } elseif (is_array($value)) {
            $value = implode(', ', $value);
        }

        return (string) ($value ?? '');
    }

    /**
     * Resolve a 'cta_url' variable mapping to an actual link:
     * - 'record': the automation's own subject — Deal or Lead, whichever it is.
     * - 'deal': the Deal specifically (null for a lead-subject automation —
     *   a lead isn't tied to exactly one deal, so there's nothing to link to).
     * - 'lead': the underlying Lead/contact (via resolveLeadFor()).
     * - 'custom': a typed URL, merge-tags resolved (unescaped — same as any
     *   other CTA URL target; renderTemplateText() escapes it once for HTML).
     *
     * @param  array<string, mixed>  $mapping
     */
    protected function resolveCtaUrl(Deal|Lead $subject, array $mapping): ?string
    {
        $target = $mapping['cta_target'] ?? 'record';

        return match ($target) {
            'record' => $subject instanceof Lead ? $this->buildLeadUrl($subject) : $this->buildDealUrl($subject),
            'deal' => $subject instanceof Deal ? $this->buildDealUrl($subject) : null,
            'lead' => ($lead = $this->resolveLeadFor($subject)) ? $this->buildLeadUrl($lead) : null,
            'custom' => $this->renderPlainTemplateText($subject, $mapping['cta_custom_url'] ?? null) ?: null,
            default => null,
        };
    }

    /**
     * Absolute URL to a Deal's detail page, rewritten for the company's own
     * domain when white-labeled (getDomainSpecificUrl() no-ops otherwise —
     * see app/Helper/start.php — same mechanism app/Notifications/* use).
     */
    protected function buildDealUrl(Deal $deal): string
    {
        return getDomainSpecificUrl(route('deals.show', $deal->id), $deal->company);
    }

    /**
     * Absolute URL to a Lead's detail page, domain-rewritten as above.
     */
    protected function buildLeadUrl(Lead $lead): string
    {
        return getDomainSpecificUrl(route('lead-contact.show', $lead->id), $lead->company);
    }

    /**
     * Log an automation action execution.
     */
    protected function logAction(
        Deal|Lead $subject,
        ?DealAutomation $automation,
        string $description,
        string $status = DealAutomationLog::STATUS_SUCCESS,
        ?string $channel = null,
        ?array $details = null,
    ): void {
        if (! $automation) {
            return;
        }

        try {
            DealAutomationLog::create([
                'company_id' => $subject->company_id,
                'deal_id' => $subject instanceof Deal ? $subject->id : null,
                'lead_id' => $subject instanceof Lead ? $subject->id : null,
                'automation_id' => $automation->id,
                'run_id' => $this->currentRunId,
                'action' => $description,
                'status' => $status,
                'channel' => $channel,
                'details' => $details,
                'executed_at' => now(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log automation action', [
                'subject_type' => $subject instanceof Lead ? 'lead' : 'deal',
                'subject_id' => $subject->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fetch a pipeline stage by ID.
     *
     * @param  int  $id
     * @return PipelineStage|null
     */
    protected function getStage($id)
    {
        return PipelineStage::find($id);
    }
}
