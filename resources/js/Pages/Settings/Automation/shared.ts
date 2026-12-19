import { CSSProperties } from "react";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { ActionType, LogChannel, LogStatus, TriggerKey } from "./types";

const ACTION_TYPE_ICON: Record<ActionType, string> = {
    stage_transition: "layers",
    set_field_value: "edit",
    lock_deal: "lock",
    send_email: "mail",
    send_nova_message: "bot",
    create_task: "check-square",
    create_note: "file-text",
    meta_conversion: "target",
    wait: "clock",
    assign_lead_owner: "user",
    assign_relationship_manager: "users",
};

export function actionTypeIcon(actionType: ActionType): string {
    return ACTION_TYPE_ICON[actionType] ?? "info";
}

/** English description of a step type. Render with actionTypeDescription(). */
export function actionTypeSubtitle(actionType: ActionType): string {
    switch (actionType) {
        case "stage_transition":
            return "Moves the deal to a pipeline stage";
        case "set_field_value":
            return "Sets a field to a fixed value";
        case "lock_deal":
            return "Locks the deal from further edits";
        case "send_email":
            return "Sends an email from a template";
        case "send_nova_message":
            return "Sends a Zoho Cliq bot message via Nova";
        case "create_task":
            return "Creates a task";
        case "create_note":
            return "Adds a note";
        case "meta_conversion":
            return "Sends a Meta Conversion event";
        case "wait":
            return "Pauses the flow before continuing";
        case "assign_lead_owner":
            return "Hands the lead to a user, or to the next person in a pool";
        case "assign_relationship_manager":
            return "Adds a relationship manager with the same access as the owner";
        default:
            return "";
    }
}

/**
 * A step type's one-line description in the user's language:
 * `app.automation.actionTypeDescriptions.*`, falling back to the English text.
 */
export function actionTypeDescription(t: (key: string) => string, actionType: ActionType): string {
    const key = `app.automation.actionTypeDescriptions.${actionType}`;
    const translated = t(key);
    return translated && translated !== key ? translated : actionTypeSubtitle(actionType);
}

const ACTION_TYPE_LABEL: Record<ActionType, string> = {
    stage_transition: "Move stage",
    set_field_value: "Set field value",
    lock_deal: "Lock deal",
    send_email: "Send email",
    send_nova_message: "Send Nova message",
    create_task: "Create task",
    create_note: "Add note",
    meta_conversion: "Meta conversion",
    wait: "Wait",
    assign_lead_owner: "Assign lead owner",
    assign_relationship_manager: "Add relationship manager",
};

/** English name of a step type, for hook-free code (summaries, logs). Render with actionTypeName(). */
export function actionTypeLabel(actionType: ActionType): string {
    return ACTION_TYPE_LABEL[actionType] ?? actionType;
}

/**
 * A step type's name in the user's language: `app.automation.actionTypes.*` in the
 * lang files, falling back to the English name for a type with no key yet.
 */
export function actionTypeName(t: (key: string) => string, actionType: ActionType): string {
    const key = `app.automation.actionTypes.${actionType}`;
    const translated = t(key);
    return translated && translated !== key ? translated : actionTypeLabel(actionType);
}

const TRIGGER_LABEL: Record<TriggerKey, string> = {
    deal_created: "Deal Created",
    deal_updated: "Deal Updated",
    followup_created: "Follow-up Created",
    custom_field_updated: "Custom Field Updated",
    lead_created: "Lead Created",
    lead_updated: "Lead Updated",
    lead_followup_created: "Lead Follow-up Created",
    meeting_attended: "Meeting Attended",
    deal_payment_received: "Payment Received",
    date_based: "Specific Date / Birthday",
    lead_created_api: "Lead Created (via API)",
    lead_updated_api: "Lead Updated (via API)",
    deal_created_api: "Deal Created (via API)",
    deal_updated_api: "Deal Updated (via API)",
    financial_assessment_finalised: "Financial Assessment Finalised",
    financial_assessment_verified: "Financial Assessment Verified",
    financial_assessment_stale: "Financial Assessment Stale",
    lead_entry_received: "Lead Entry Received",
    manual: "Manual (Run now)",
};

/** English source string — wrap with td() at the render site. */
export function triggerLabel(trigger: TriggerKey | null): string {
    return trigger ? (TRIGGER_LABEL[trigger] ?? trigger) : "No trigger";
}

/** Which automation subject_type(s) each trigger applies to — matches the
 * data-subject gating in deal-automation/edit.blade.php's #trigger select. */
export const TRIGGER_SUBJECT: Record<TriggerKey, "deal" | "lead" | "any"> = {
    deal_created: "deal",
    deal_updated: "deal",
    followup_created: "deal",
    custom_field_updated: "any",
    lead_created: "lead",
    lead_updated: "lead",
    lead_followup_created: "lead",
    meeting_attended: "any",
    deal_payment_received: "deal",
    date_based: "any",
    lead_created_api: "lead",
    lead_updated_api: "lead",
    deal_created_api: "deal",
    deal_updated_api: "deal",
    financial_assessment_finalised: "lead",
    financial_assessment_verified: "lead",
    financial_assessment_stale: "lead",
    lead_entry_received: "lead",
    manual: "any",
};

const TRIGGER_ICON: Record<TriggerKey, string> = {
    deal_created: "zap",
    deal_updated: "edit",
    followup_created: "calendar",
    custom_field_updated: "layers",
    lead_created: "zap",
    lead_updated: "edit",
    lead_followup_created: "calendar",
    meeting_attended: "check-square",
    deal_payment_received: "check-square",
    date_based: "clock",
    lead_created_api: "zap",
    lead_updated_api: "edit",
    deal_created_api: "zap",
    deal_updated_api: "edit",
    financial_assessment_finalised: "check-square",
    financial_assessment_verified: "check-square",
    financial_assessment_stale: "clock",
    lead_entry_received: "zap",
    manual: "play",
};

/** Plain-language explanation of exactly what fires each trigger, rendered
 * under the trigger selector in the automation builder. The "via API" ones
 * exist because the API-token-authenticated write endpoints
 * (DealContactApiController, DealCreationService) persist with
 * saveQuietly() — the normal (non-API) triggers below never see those
 * writes at all, regardless of anything an automation's conditions check. */
const TRIGGER_EXPLANATION: Record<TriggerKey, string> = {
    deal_created: "Fires when a deal is created from inside the CRM — the New Deal form, deal gathering flow, or a lead being converted to a deal. Does not fire for deals created via the external API.",
    deal_updated: "Fires when a deal is edited from inside the CRM — the deal detail page, table quick-edit, stage moves, or another automation's own action. Does not fire for deals updated via the external API.",
    followup_created: "Fires when a follow-up is added to a deal.",
    custom_field_updated: "Fires when a custom field value changes on the deal or lead.",
    lead_created: "Fires when a lead is created from inside the CRM — the New Lead form, an import, or the public lead-capture form. Does not fire for leads created via the external API (unless the API call was made with notify enabled).",
    lead_updated: "Fires when a lead is edited from inside the CRM — the lead detail page or the table's inline quick-edit pickers (status, temperature, owner, etc). Does not fire for leads updated via the external API (unless the API call was made with notify enabled).",
    lead_followup_created: "Fires when a follow-up is added to a lead.",
    meeting_attended: "Fires when a meeting is logged as Attended — for deal automations when the meeting is on a deal, for lead automations when it is on a lead with no deal — from the attendance confirmation prompt or the meeting's edit form. Fires each time a meeting's outcome changes into Attended; re-saving an already-attended meeting does not re-fire (no-show, cancelled, rescheduled and partial never do). Optionally limit it to particular meeting types.",
    deal_payment_received: "Fires once per payment, when a deal's payment is confirmed as paid — online payment settled, bank transfer confirmed, or a completed payment pushed from the payment system. Runs even though the deal now has a paid request (every other deal trigger skips those). Use it for the Meta Purchase event, with the value set to Deal value.",
    date_based: "Fires once a day for every lead/deal whose configured date field matches today (e.g. a birthday or an anniversary), regardless of how or when that record was created or last updated.",
    lead_created_api: "Fires whenever an external system creates a new lead through the CRM's API (contact/create or deal/create) — this is the only reliable trigger for API-originated leads, since those API writes normally bypass the regular \"Lead Created\" trigger above.",
    lead_updated_api: "Fires whenever an external system updates an existing lead's details through the CRM's API (contact/create or deal/create) — this is the only reliable trigger for API-originated lead edits, since those API writes normally bypass the regular \"Lead Updated\" trigger above.",
    deal_created_api: "Fires whenever an external system creates a new deal through the CRM's API (deal/create) — this is the only reliable trigger for API-originated deals, since those API writes normally bypass the regular \"Deal Created\" trigger above.",
    lead_entry_received: "Fires every time a lead comes in through one of the channels the website reports (a webinar registration, a consultation booking, a lead magnet, an ad form, a package interest...), whether the lead is new or returning. Runs after the Lead Created / Updated (via API) triggers. Optionally limit it to particular channels. This is the trigger to route lead ownership from.",
    manual: "Never fires by itself. Someone opens the automation, picks a lead or deal and clicks Run now. Any automation can be run that way; choose this trigger for the ones that should only ever run on demand.",
    deal_updated_api: "Fires whenever an external system updates an existing deal through the CRM's API (deal/create with an existing lead_id) — this is the only reliable trigger for API-originated deal edits, since those API writes normally bypass the regular \"Deal Updated\" trigger above.",
    financial_assessment_finalised: "Fires when a person finalises a financial assessment on the lead page, including an update that replaces an earlier one. Assessments an external system, an import or a call script adds stay drafts until a person finalises them, so those never fire this by themselves. Use the \"change since the previous assessment\" conditions to react to movement.",
    financial_assessment_verified: "Fires when a person marks the lead's financial assessment as verified (proof checked).",
    financial_assessment_stale: "Fires once, when the lead's current financial assessment passes its refresh-due date (checked daily, so it can run up to a day late). It fires once per assessment, and also for leads that are already overdue when the automation is first switched on. Pair it with \"Create task\" to ask for a fresh assessment.",
};

/** English source string — wrap with td() at the render site. Null (no
 * trigger picked yet) returns "" so callers can skip rendering the hint. */
export function triggerExplanation(trigger: TriggerKey | null): string {
    return trigger ? (TRIGGER_EXPLANATION[trigger] ?? "") : "";
}

export function triggerIcon(trigger: TriggerKey | null): string {
    return trigger ? (TRIGGER_ICON[trigger] ?? "zap") : "zap";
}

const CHANNEL_ICON: Record<LogChannel, string> = {
    stage: "layers",
    field: "edit",
    lock: "lock",
    email: "mail",
    nova: "bot",
    task: "check-square",
    note: "file-text",
    meta: "target",
    wait: "clock",
    owner: "user",
};

export function channelIcon(channel: LogChannel | null): string {
    return channel ? (CHANNEL_ICON[channel] ?? "info") : "info";
}

export type PillVariant = "blue" | "green" | "amber" | "red" | "gray" | "teal" | "navy";

export function statusToVariant(status: LogStatus): PillVariant {
    if (status === "success") return "green";
    if (status === "failed") return "red";
    return "gray";
}

/**
 * Background/color for the round channel-icon avatar in activity feeds.
 * Deliberately not the same palette as the status pill next to it: only
 * success (green) and failed (red) get a tinted avatar, skipped stays neutral.
 */
export function statusIconWrap(status: LogStatus): CSSProperties {
    if (status === "success") return { background: T.BLUE_LIGHT, color: T.BLUE_DARK };
    if (status === "failed") return { background: T.RED_SOFT, color: T.RED };
    return { background: T.GRAY, color: T.GRAY_DARK };
}

/** "5 minutes" / "1 day" / "Runs immediately" — real config, not a computed average. */
export function formatWaitConfig(
    value: number | null,
    unit: string | null,
    labels: { immediate: string; unitLabel: (unit: string) => string },
): string {
    if (!value) return labels.immediate;
    return `${value} ${labels.unitLabel(unit ?? "days")}`;
}
