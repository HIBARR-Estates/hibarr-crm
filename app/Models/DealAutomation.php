<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DealAutomation extends BaseModel
{
    use HasFactory;

    protected $table = 'deal_automations';

    protected $fillable = [
        'name',
        'category',
        'pipeline_id',
        'subject_type',
        'trigger',
        'date_field',
        'date_recurrence',
        'meeting_type_ids',
        'entry_channel_uuids',
        'entry_channel_include_descendants',
        'wait_duration_value',
        'wait_duration_unit',
        'active',
        'priority',
        'condition_logic',
    ];

    /**
     * Subject-type constants — which model this automation runs against.
     */
    public const SUBJECT_DEAL = 'deal';

    public const SUBJECT_LEAD = 'lead';

    /**
     * Trigger constants. TRIGGER_DATE_BASED fires from the daily scheduler
     * (deal-automations:process-date-triggers) when a record's configured date
     * field matches — birthdays, anniversaries, one-off dates.
     */
    public const TRIGGER_DATE_BASED = 'date_based';

    public const TRIGGER_LEAD_FOLLOWUP_CREATED = 'lead_followup_created';

    /**
     * Fire when a meeting's attendance outcome is logged as "Attended"
     * (MeetingAttendanceConfirmationService — the confirmation prompt or the
     * meeting's own edit form). One trigger for both subjects: a meeting
     * attached to a deal runs the deal-scoped automations, a lead-only meeting
     * runs the lead-scoped ones (the automation's own subject type is the
     * differentiator). Used to send the Meta "Contact" conversion once a lead
     * actually shows up.
     */
    public const TRIGGER_MEETING_ATTENDED = 'meeting_attended';

    /**
     * Fires once per payment, when a deal's payment is confirmed as paid
     * (DealPaymentService::markConfirmed — online payment settled, bank
     * transfer confirmed, or OL pushing a completed payment). Used to send the
     * Meta "Purchase" conversion. Unlike every other deal trigger it still runs
     * for a deal that already has a paid request — that is exactly its moment.
     */
    public const TRIGGER_DEAL_PAYMENT_RECEIVED = 'deal_payment_received';

    /**
     * "Via API" triggers fire explicitly from the external, API-token-
     * authenticated write paths (DealContactApiController, DealCreationService)
     * — those paths persist with saveQuietly(), which never fires the normal
     * lead_created/lead_updated/deal_created/deal_updated triggers at all, so
     * an automation that needs to react to API-originated records has no
     * other way to see them. See DealAutomationService::processLead()/
     * process() call sites in those classes for exactly what fires each one.
     */
    public const TRIGGER_LEAD_CREATED_API = 'lead_created_api';

    public const TRIGGER_LEAD_UPDATED_API = 'lead_updated_api';

    public const TRIGGER_DEAL_CREATED_API = 'deal_created_api';

    public const TRIGGER_DEAL_UPDATED_API = 'deal_updated_api';

    /**
     * Lead financial assessment triggers (lead-subject automations only). The first two fire when
     * a person finalises / verifies an assessment on the lead page; the stale one fires from a
     * daily scheduler once the current final assessment passes its refresh-due date, and fires
     * once per assessment (see FinancialStaleScanner).
     */
    public const TRIGGER_FINANCIAL_ASSESSMENT_FINALISED = 'financial_assessment_finalised';

    public const TRIGGER_FINANCIAL_ASSESSMENT_VERIFIED = 'financial_assessment_verified';

    public const TRIGGER_FINANCIAL_ASSESSMENT_STALE = 'financial_assessment_stale';

    /**
     * Fires once for every entry the backend (OL) reports for a lead, new or returning: the lead came
     * in through a channel (a webinar registration, a consultation booking...). Runs after
     * lead_created_api / lead_updated_api. Lead automations only; this is what routes ownership.
     * Scoped by entry_channel_uuids (see DealAutomationService::matchesTriggerScope()).
     */
    public const TRIGGER_LEAD_ENTRY_RECEIVED = 'lead_entry_received';

    /**
     * "Manual" automations never fire from an event: someone picks a lead or deal and clicks Run
     * (DealAutomationService::runManual()). Any automation can also be run by hand whatever its own
     * trigger is; this trigger is for the ones that should ONLY ever run that way.
     */
    public const TRIGGER_MANUAL = 'manual';

    /**
     * How a date_based trigger repeats: on the matching month/day every year
     * (birthdays/anniversaries) or only on the exact date, once ever.
     */
    public const DATE_RECURRENCE_YEARLY = 'yearly';

    public const DATE_RECURRENCE_ONCE = 'once';

    /**
     * How an automation's conditions combine: ALL requires every condition to
     * pass (the historical, and still default, behavior); ANY requires just
     * one. Shared by DealAutomationService and LeadAutomationService.
     */
    public const CONDITION_LOGIC_ALL = 'all';

    public const CONDITION_LOGIC_ANY = 'any';

    protected $casts = [
        'active' => 'boolean',
        'priority' => 'integer',
        'meeting_type_ids' => 'array',
        'entry_channel_uuids' => 'array',
        'entry_channel_include_descendants' => 'boolean',
    ];

    /**
     * The one order automations are listed in: highest priority first (the order they run in, see
     * DealAutomationService::getAutomations()), then by name, then id so equal names never swap places.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<static>  $query
     */
    public function scopeListOrder($query): void
    {
        $query->orderByDesc('priority')->orderBy('name')->orderBy('id');
    }

    /**
     * Get the pipeline associated with the automation.
     */
    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(LeadPipeline::class, 'pipeline_id');
    }

    /**
     * Get the conditions for the automation.
     */
    public function conditions(): HasMany
    {
        return $this->hasMany(DealAutomationCondition::class, 'deal_automation_id');
    }

    /**
     * Get the actions for the automation.
     */
    public function actions(): HasMany
    {
        return $this->hasMany(DealAutomationAction::class, 'deal_automation_id');
    }
}
