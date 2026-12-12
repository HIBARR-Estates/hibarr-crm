import { DealAutomationAction } from "../types";

/**
 * The only fields each action type owns — mirrors
 * AutomationFieldCatalog::ACTION_FIELDS on the server, which applies the same
 * reduction again before validating.
 *
 * An action in the builder carries every field a step has ever had: switching a
 * step from "Assign owner" to "Meta conversion" keeps the old step's values in
 * state. Sending only what the chosen type owns means a leftover value can never
 * trip a validation rule belonging to a different step type.
 */
export const ACTION_FIELDS: Record<string, (keyof DealAutomationAction)[]> = {
    stage_transition: ["target_stage_id", "target_pipeline_id", "forward_only"],
    set_field_value: ["field_name", "field_value"],
    lock_deal: [],
    send_email: ["email_template_id", "recipient_types", "recipient_user_ids", "recipient_emails"],
    send_nova_message: ["title", "content", "recipient_types", "recipient_user_ids", "recipient_emails"],
    create_task: [
        "title",
        "content",
        "assignee_type",
        "assignee_user_id",
        "assigner_type",
        "assigner_user_id",
        "due_date_delta_value",
        "due_date_delta_unit",
        "due_time",
    ],
    create_note: ["title", "content", "assigner_type", "assigner_user_id"],
    meta_conversion: ["meta_event_name", "meta_event_value", "meta_event_value_source"],
    wait: ["wait_duration_value", "wait_duration_unit"],
    assign_lead_owner: ["assign_strategy", "assign_user_id", "assign_pool_id", "assign_when_owned", "assign_notify"],
    assign_relationship_manager: ["assign_user_id", "assign_can_see_commission"],
};

/** An action reduced to `action_type` plus the fields its type owns. */
export function serializeAction(action: DealAutomationAction): Record<string, unknown> {
    const owned = ACTION_FIELDS[action.action_type] ?? [];
    const out: Record<string, unknown> = { action_type: action.action_type };
    for (const key of owned) {
        out[key] = action[key] ?? null;
    }
    return out;
}
