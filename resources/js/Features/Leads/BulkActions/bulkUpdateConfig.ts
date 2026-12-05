import type { FilterOption } from "@/contexts/FilterContext";
import {
    asArray,
    type BulkUpdateFieldDef,
    type BulkUpdateValue,
} from "@/Features/BulkActions/bulkUpdateFields";

export type { BulkUpdateFieldDef };
export { groupBulkUpdateFieldsBySection } from "@/Features/BulkActions/bulkUpdateFields";

export interface BulkUpdateOptionsInput {
    categories?: Array<{ id: number; category_name?: string; name?: string }>;
    sources?: Array<{ id: number; type: string }>;
    origins?: Array<{ id: number; name: string }>;
    /** Placeholder for the origin search box (already translated). */
    originSearchPlaceholder?: string;
    employees?: Array<{ id: number; name: string }>;
    leadAgents?: Array<{
        id: number;
        name?: string;
        user?: { id: number; name?: string } | null;
    }>;
    /** Both relationship-manager flags are on: shows the Relationship managers field. Enforced server-side too. */
    relationshipManagersEnabled?: boolean;
    /** Unlocks the Admin section (added by / referrer). Enforced server-side too. */
    isAdmin?: boolean;
    temperatures?: FilterOption[];
    leadLifecycleStatuses?: Array<{
        id: number;
        label: string;
        key?: string;
    }>;
}

const numberOrNull = (value: BulkUpdateValue) =>
    value == null || value === "" ? null : Number(value);

/**
 * Option-backed lead fields available in the Bulk update workbench.
 * Controls reuse the filter modal vocabulary (pills / temperature / checklist).
 */
export function createLeadBulkUpdateFields(
    props: BulkUpdateOptionsInput,
): BulkUpdateFieldDef[] {
    const categories = (props.categories ?? []).map((category) => ({
        value: category.id,
        label: category.category_name || category.name || String(category.id),
    }));

    const sources = (props.sources ?? []).map((source) => ({
        value: source.id,
        label: source.type,
    }));

    const origins = (props.origins ?? []).map((origin) => ({
        value: origin.id,
        label: origin.name,
    }));

    const employees = (props.employees ?? []).map((employee) => ({
        value: employee.id,
        label: employee.name,
    }));

    const temperatures =
        (props.temperatures?.length ?? 0) > 0
            ? props.temperatures!
            : [
                  { value: "hot", label: "Hot" },
                  { value: "warm", label: "Warm" },
                  { value: "cold", label: "Cold" },
              ];

    const statuses = (props.leadLifecycleStatuses ?? []).map((status) => ({
        value: status.id,
        label: status.label,
    }));

    // One entry per user — the same person can hold several agent records.
    const seenUserIds = new Set<number>();
    const leadAgents = (props.leadAgents ?? [])
        .filter((agent) => {
            const userId = agent.user?.id;
            if (!userId || seenUserIds.has(userId)) return false;
            seenUserIds.add(userId);
            return true;
        })
        .map((agent) => ({
            value: agent.id,
            label: agent.user?.name || agent.name || `#${agent.id}`,
        }));

    return [
        {
            key: "category_ids",
            label: "Categories",
            section: "Assignment",
            control: "pills",
            clearable: true,
            hint: "Replaces existing categories",
            confirmNote: "Existing categories are replaced, not added to.",
            options: categories,
            toPayload: (value) => ({
                category_ids: asArray(value).map(Number).filter(Boolean),
            }),
        },
        {
            key: "source_id",
            label: "Source",
            section: "Assignment",
            control: "pills-single",
            clearable: true,
            options: sources,
            toPayload: (value) => ({ source_id: numberOrNull(value) }),
        },
        {
            key: "lead_origin_id",
            label: "Origin",
            section: "Assignment",
            control: "checklist-single",
            clearable: true,
            options: origins,
            searchPlaceholder: props.originSearchPlaceholder,
            toPayload: (value) => ({ lead_origin_id: numberOrNull(value) }),
        },
        {
            key: "lead_owner",
            label: "Lead owner",
            section: "Assignment",
            control: "checklist-single",
            clearable: true,
            options: employees,
            toPayload: (value) => ({ lead_owner: numberOrNull(value) }),
        },
        // Add / remove / replace the relationship managers of every selected lead. Only offered while
        // both flags are on; the server refuses the field otherwise.
        ...(props.relationshipManagersEnabled
            ? [
                  {
                      key: "relationship_managers",
                      label: "Relationship managers",
                      section: "Assignment",
                      control: "checklist" as const,
                      clearable: true,
                      options: employees,
                      modes: [
                          {
                              value: "add",
                              label: "Add",
                              confirmNote:
                                  "They get the same access as the lead owner and are notified once. The owner is skipped.",
                          },
                          {
                              value: "remove",
                              label: "Remove",
                              confirmNote:
                                  "They lose access to these leads unless they have it another way.",
                          },
                          {
                              value: "replace",
                              label: "Replace all",
                              confirmNote:
                                  "Every current relationship manager on these leads is removed first. Clearing the list removes them all.",
                          },
                      ],
                      defaultMode: "add",
                      isReady: (value: BulkUpdateValue, mode?: string) =>
                          mode === "replace" || asArray(value).length > 0,
                      toPayload: (value: BulkUpdateValue, mode?: string) => ({
                          relationship_manager_ids: asArray(value)
                              .map(Number)
                              .filter(Boolean),
                          relationship_manager_mode: mode ?? "add",
                      }),
                  },
              ]
            : []),
        {
            key: "temperature",
            label: "Temperature",
            section: "Classification",
            control: "temperature",
            clearable: true,
            options: temperatures,
            toPayload: (value) => ({
                temperature:
                    value == null || value === "" ? null : String(value),
            }),
        },
        {
            key: "lead_lifecycle_status_id",
            label: "Status",
            section: "Classification",
            control: "pills-single",
            clearable: true,
            options: statuses,
            toPayload: (value) => ({
                lead_lifecycle_status_id: numberOrNull(value),
            }),
        },
        {
            key: "has_joined_the_whatsapp_group",
            label: "Joined WhatsApp group",
            section: "Engagement",
            control: "pills-single",
            clearable: false,
            options: [
                { value: "1", label: "Yes" },
                { value: "0", label: "No" },
            ],
            toPayload: (value) => ({
                has_joined_the_whatsapp_group:
                    value === true || value === 1 || value === "1",
            }),
        },
        // Admin only — both reassign ownership-ish data, so they are gated in
        // LeadContactController::applyBulkUpdateFields as well as here.
        ...(props.isAdmin
            ? [
                  {
                      key: "added_by",
                      label: "Added by",
                      section: "Admin",
                      control: "checklist-single" as const,
                      clearable: false,
                      hint: "Changes who counts as the creator for permissions",
                      confirmNote:
                          "Reassigning 'added by' changes which non-admins can see these leads.",
                      options: employees,
                      toPayload: (value: BulkUpdateValue) => ({
                          added_by: numberOrNull(value),
                      }),
                  },
                  {
                      key: "referred_by_agent_id",
                      label: "Referrer",
                      section: "Admin",
                      control: "checklist-single" as const,
                      clearable: false,
                      hint: "Write-once — leads that already have a referrer are skipped",
                      confirmNote: [
                          "Leads that already have a referrer keep it — the referrer can never be reassigned.",
                          "Setting a referrer grants them access: these leads appear on that partner's dashboard with the client's full name. Email and phone stay hidden.",
                      ],
                      options: leadAgents,
                      toPayload: (value: BulkUpdateValue) => ({
                          referred_by_agent_id: numberOrNull(value),
                      }),
                  },
              ]
            : []),
    ];
}
