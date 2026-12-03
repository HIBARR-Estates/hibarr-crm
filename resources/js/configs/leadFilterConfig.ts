import { FilterConfig, type FilterFieldConfig } from "@/contexts/FilterContext";

const YES_NO_OPTIONS = [
    { value: "1", label: "Yes" },
    { value: "0", label: "No" },
];

/** Marketing flags can also be "not recorded": the lead never reached the funnel. */
const ENGAGEMENT_FLAG_OPTIONS = [
    ...YES_NO_OPTIONS,
    { value: "unknown", label: "Not recorded" },
];

const OPTION_CUSTOM_FIELD_TYPES = new Set([
    "select",
    "radio",
    "checkbox",
    "multiselect",
]);

type LeadCustomFieldDef = {
    id: number;
    label?: string;
    name?: string;
    type?: string;
    values?: unknown;
};

function optionValuesOf(field: LeadCustomFieldDef): string[] {
    const raw = field.values;
    if (!Array.isArray(raw)) return [];
    return raw
        .map((value) => String(value ?? "").trim())
        .filter((value) => value !== "");
}

/** Option-valued lead custom fields → filter controls under Custom Fields. */
export function buildLeadCustomFieldFilterFields(
    customFields: LeadCustomFieldDef[] = [],
): FilterFieldConfig[] {
    return customFields
        .filter(
            (field) =>
                OPTION_CUSTOM_FIELD_TYPES.has(String(field.type ?? "")) &&
                optionValuesOf(field).length > 0,
        )
        .map((field) => {
            const options = optionValuesOf(field).map((value) => ({
                value,
                label: value,
            }));

            return {
                key: `cf_${field.id}`,
                exclusions: ["not_in", "empty"] as FilterFieldConfig["exclusions"],
                label: field.label || field.name || `Field ${field.id}`,
                type: "multiselect" as const,
                control:
                    options.length > 12
                        ? ("checklist" as const)
                        : ("pills" as const),
                sentence: (
                    field.label ||
                    field.name ||
                    "custom field"
                ).toLowerCase(),
                section: "Custom Fields",
                options,
            };
        });
}

/** What the Financial filters offer (null/absent while financial assessments are off). */
export interface FinancialFilterOptions {
    types: Array<{ value: string; label: string }>;
    certainties: Array<{ value: string; label: string }>;
    reporting_currency: string;
}

/**
 * Filters over a lead's current final financial assessment. Amounts are in the
 * company's reporting currency; a lead with no assessment never matches a figure.
 */
export function buildFinancialFilterFields(
    options: FinancialFilterOptions,
): FilterFieldConfig[] {
    const section = "Financial";
    const currency = options.reporting_currency
        ? ` (${options.reporting_currency})`
        : "";

    return [
        {
            key: "fa_has",
            label: "Assessment",
            type: "select",
            control: "segmented",
            sentence: "financial assessment",
            section,
            options: [
                { value: "any", label: "Assessed" },
                { value: "none", label: "Not assessed" },
                { value: "stale", label: "Refresh overdue" },
                { value: "draft", label: "Draft in progress" },
            ],
        },
        {
            key: "fa_verified",
            label: "Financially verified",
            type: "select",
            control: "segmented",
            sentence: "financially verified",
            section,
            options: [
                { value: "1", label: "Verified" },
                { value: "0", label: "Not verified yet" },
            ],
        },
        {
            key: "fa_available_now",
            label: `Available now${currency}`,
            type: "numberrange",
            control: "scoreRange",
            sentence: "available now",
            section,
        },
        {
            key: "fa_income_monthly",
            label: `Monthly income${currency}`,
            type: "numberrange",
            control: "scoreRange",
            sentence: "monthly income",
            section,
        },
        {
            key: "fa_disposable_monthly",
            label: `Disposable per month${currency}`,
            type: "numberrange",
            control: "scoreRange",
            sentence: "disposable per month",
            section,
        },
        {
            key: "fa_age_days_max",
            label: "Assessed within",
            type: "select",
            control: "segmented",
            sentence: "assessed within",
            section,
            options: [
                { value: "30", label: "30 days" },
                { value: "90", label: "90 days" },
                { value: "180", label: "6 months" },
                { value: "365", label: "1 year" },
            ],
        },
        // A type and a certainty picked together describe the same line.
        {
            key: "fa_type",
            exclusions: ["not_in"],
            exclusionLabels: { in: "Has a line of", not_in: "Has no line of" },
            label: "Line type",
            type: "multiselect",
            control: options.types.length > 12 ? "checklist" : "pills",
            sentence: "line type",
            section,
            options: options.types,
        },
        {
            key: "fa_certainty",
            label: "Line certainty",
            type: "multiselect",
            control: "pills",
            sentence: "line certainty",
            section,
            options: options.certainties,
        },
    ];
}

/**
 * Schema for the Leads filter modal. `type` drives URL/draft state in
 * FilterContext; `control` picks the visual treatment in LeadFilterModal.
 */
export const createLeadFilterConfig = (props: any): FilterConfig => ({
    routeName: "lead-contact.index",
    title: "Lead Filters",
    // filterFacets isn't scoped to the drafted filter combination (it's a
    // whole-visible-set count, see LeadFilterFacetsService's docblock), but
    // the old unscoped reload still re-fetched it on every filter change —
    // keep that refresh so the modal's counts don't go stale against
    // underlying data changes for the rest of the session.
    only: ["leads", "filters", "filterFacets"],
    fields: [
        {
            key: "search",
            label: "Search",
            type: "text",
            placeholder: "Search leads by contact name, email, company...",
            span: 24,
        },

        // ── General ──────────────────────────────────────────────
        {
            key: "temperature",
            exclusions: ["not_in", "empty"],
            label: "Temperature",
            type: "multiselect",
            control: "temperature",
            facetKey: "temperature",
            sentence: "temperature",
            section: "General",
            options: props.temperatures || [],
        },
        {
            key: "lifecycle_status_id",
            exclusions: ["not_in", "empty"],
            label: "Status",
            type: "multiselect",
            control: "pills",
            facetKey: "lifecycle_status_id",
            sentence: "status",
            section: "General",
            options:
                props.leadLifecycleStatuses?.map(
                    (status: { id: number; label: string }) => ({
                        value: status.id,
                        label: status.label,
                    }),
                ) || [],
        },
        {
            key: "next_action",
            label: "Next action",
            type: "select",
            control: "segmented",
            sentence: "next action",
            section: "General",
            options: [
                { value: "overdue", label: "Overdue" },
                { value: "today", label: "Today" },
                { value: "week", label: "Next 7 days" },
                { value: "none", label: "None" },
                { value: "not_overdue", label: "Not overdue" },
            ],
        },
        {
            key: "contact_status",
            label: "First contact",
            type: "select",
            control: "segmented",
            sentence: "first contact",
            section: "General",
            options: [
                { value: "contacted", label: "Contacted" },
                { value: "uncontacted", label: "Not contacted" },
            ],
        },
        {
            key: "lead_type",
            label: "Lead type",
            type: "select",
            control: "segmented",
            sentence: "lead type",
            section: "General",
            options: [
                { value: "lead", label: "Lead" },
                { value: "client", label: "Client" },
            ],
        },
        {
            key: "start_date",
            label: props.filterV2 ? "Created" : "Created from",
            type: "date",
            control: "datePresets",
            sentence: "created",
            section: "General",
        },
        // Backend needs both start_date and end_date. In v2 the date-range
        // control writes both, so this stays hidden; on the legacy form it has
        // to render as its own picker or the range can never be completed.
        {
            key: "end_date",
            label: "Created to",
            type: "date",
            section: "General",
            hidden: Boolean(props.filterV2),
        },

        // ── Assignment & source ──────────────────────────────────
        {
            key: "lead_source",
            exclusions: ["not_in", "empty"],
            label: "Source",
            type: "multiselect",
            control: "pills",
            facetKey: "lead_source",
            sentence: "source",
            section: "Assignment & Source",
            options:
                props.sources?.map((source: any) => ({
                    value: source.id,
                    label: source.type,
                })) || [],
        },
        {
            key: "lead_origin",
            exclusions: ["not_in", "empty"],
            label: "Origin",
            type: "multiselect",
            control: "pills",
            facetKey: "lead_origin",
            sentence: "origin",
            section: "Assignment & Source",
            options:
                props.origins?.map((origin: { id: number; name: string }) => ({
                    value: origin.id,
                    label: origin.name,
                })) || [],
        },
        {
            key: "category_id",
            exclusions: ["not_in", "empty"],
            label: "Categories",
            type: "multiselect",
            control: "pills",
            facetKey: "category_id",
            sentence: "category",
            section: "Assignment & Source",
            options:
                props.categories?.map((category: any) => ({
                    value: category.id,
                    label: category.category_name,
                })) || [],
        },
        {
            key: "lead_owner_id",
            exclusions: ["not_in", "empty", "any"],
            label: "Lead owner",
            type: "multiselect",
            control: "checklist",
            facetKey: "lead_owner_id",
            sentence: "owner",
            section: "Assignment & Source",
            placeholder: "Search agents…",
            options:
                props.employees?.map((employee: any) => ({
                    value: employee.id,
                    label: employee.name,
                })) || [],
        },
        {
            // Relationship managers work a lead alongside its owner. A lead can have
            // several, so this matches any of them; hidden while the feature is off.
            key: "relationship_manager_id",
            exclusions: ["not_in", "empty", "any"],
            label: "Relationship manager",
            type: "multiselect",
            control: "checklist",
            facetKey: "relationship_manager_id",
            sentence: "relationship manager",
            section: "Assignment & Source",
            placeholder: "Search agents…",
            hidden: !props.relationshipManagersEnabled,
            options:
                props.employees?.map((employee: any) => ({
                    value: employee.id,
                    label: employee.name,
                })) || [],
        },
        {
            key: "referred_by_agent_id",
            exclusions: ["not_in", "empty", "any"],
            label: "Referrer",
            type: "multiselect",
            control: "checklist",
            facetKey: "referred_by_agent_id",
            sentence: "referrer",
            section: "Assignment & Source",
            placeholder: "Search partners…",
            options:
                props.leadAgents?.map((agent: any) => ({
                    value: agent.id,
                    label: agent.user?.name || agent.name || `#${agent.id}`,
                })) || [],
        },
        {
            key: "added_by_id",
            exclusions: ["not_in"],
            label: "Added by",
            type: "multiselect",
            control: "checklist",
            facetKey: "added_by_id",
            sentence: "added by",
            section: "Assignment & Source",
            placeholder: "Search people…",
            options:
                props.employees?.map((employee: any) => ({
                    value: employee.id,
                    label: employee.name,
                })) || [],
        },

        // ── Profile ───────────────────────────────────────────────
        {
            key: "gender",
            exclusions: ["not_in", "empty"],
            label: "Gender",
            type: "multiselect",
            control: "pills",
            facetKey: "gender",
            sentence: "gender",
            section: "Profile",
            options: props.genders || [],
        },
        {
            key: "preferred_contact_time",
            exclusions: ["not_in", "empty"],
            label: "Preferred contact time",
            type: "multiselect",
            control: "pills",
            facetKey: "preferred_contact_time",
            sentence: "preferred contact time",
            section: "Profile",
            options: props.preferredContactTimes || [],
        },
        {
            key: "age_range",
            exclusions: ["not_in", "empty"],
            label: "Age range",
            type: "multiselect",
            control: "pills",
            facetKey: "age_range",
            sentence: "age range",
            section: "Profile",
            options: props.ageRanges || [],
        },
        {
            key: "nationality",
            exclusions: ["not_in", "empty"],
            label: "Nationality",
            type: "multiselect",
            control: "tokens",
            sentence: "nationality",
            section: "Profile",
            placeholder: "Type to add nationalities…",
            options:
                props.countries?.map((country: any) => ({
                    value: country.nicename,
                    label: country.nicename,
                })) || [],
        },
        {
            key: "country",
            exclusions: ["not_in", "empty"],
            label: "Country",
            type: "multiselect",
            control: "tokens",
            sentence: "country",
            section: "Profile",
            placeholder: "Type to add countries…",
            options:
                props.countries?.map((country: any) => ({
                    value: country.nicename,
                    label: country.nicename,
                })) || [],
        },
        {
            key: "language",
            exclusions: ["not_in", "empty"],
            label: "Languages",
            type: "multiselect",
            control: "pills",
            sentence: "language",
            section: "Profile",
            options:
                props.languages?.map((language: any) => ({
                    value: language.language_code,
                    label: language.language_name,
                })) || [],
        },

        // ── Engagement ───────────────────────────────────────────
        {
            key: "has_joined_the_facebook_group",
            label: "Joined FB group",
            type: "select",
            control: "segmented",
            sentence: "joined FB group",
            section: "Engagement",
            options: ENGAGEMENT_FLAG_OPTIONS,
        },
        {
            key: "has_joined_the_whatsapp_group",
            label: "Joined WhatsApp group",
            type: "select",
            control: "segmented",
            sentence: "joined WhatsApp group",
            section: "Engagement",
            options: ENGAGEMENT_FLAG_OPTIONS,
        },
        {
            key: "has_registered_for_the_webinar",
            label: "Registered for webinar",
            type: "select",
            control: "segmented",
            sentence: "registered for webinar",
            section: "Engagement",
            options: ENGAGEMENT_FLAG_OPTIONS,
        },
        {
            key: "has_attended_the_webinar",
            label: "Attended webinar",
            type: "select",
            control: "segmented",
            sentence: "attended webinar",
            section: "Engagement",
            options: ENGAGEMENT_FLAG_OPTIONS,
        },
        {
            key: "contact_score",
            exclusions: ["empty"],
            exclusionLabels: { in: "In range", empty: "No score" },
            label: "Contact score",
            type: "numberrange",
            control: "scoreRange",
            sentence: "contact score",
            section: "Engagement",
        },

        // ── Campaign attribution (UTM) ───────────────────────────
        // Values come from what is actually recorded for leads: the first touch
        // (lead_marketing) and every later touch (lead_utm_touches).
        {
            key: "utm_source",
            exclusions: ["not_in", "empty"],
            label: "UTM Source",
            type: "multiselect",
            control: "utm",
            sentence: "utm_source",
            section: "Campaign (UTM)",
            options: props.utmSources || [],
        },
        {
            key: "utm_medium",
            exclusions: ["not_in", "empty"],
            label: "UTM Medium",
            type: "multiselect",
            control: "utm",
            sentence: "utm_medium",
            section: "Campaign (UTM)",
            options: props.utmMediums || [],
        },
        {
            key: "utm_campaign",
            exclusions: ["not_in", "empty"],
            label: "UTM Campaign",
            type: "multiselect",
            control: "utm",
            sentence: "utm_campaign",
            section: "Campaign (UTM)",
            options: props.utmCampaigns || [],
        },
        {
            key: "utm_content",
            exclusions: ["not_in", "empty"],
            label: "UTM Content",
            type: "multiselect",
            control: "utm",
            sentence: "utm_content",
            section: "Campaign (UTM)",
            options: props.utmContents || [],
        },
        {
            key: "utm_term",
            exclusions: ["not_in", "empty"],
            label: "UTM Term",
            type: "multiselect",
            control: "utm",
            sentence: "utm_term",
            section: "Campaign (UTM)",
            options: props.utmTerms || [],
        },
        {
            key: "utm_audience",
            exclusions: ["not_in", "empty"],
            label: "UTM Audience",
            type: "multiselect",
            control: "utm",
            sentence: "utm_audience",
            section: "Campaign (UTM)",
            options: props.utmAudiences || [],
        },

        // ── Custom fields (option-valued only) ───────────────────
        ...buildLeadCustomFieldFilterFields(props.customFields || []),

        // ── Financial (only while the feature is on) ──────────────
        ...(props.financial
            ? buildFinancialFilterFields(props.financial as FinancialFilterOptions)
            : []),

        // ── Qualification ─────────────────────────────────────────
        {
            key: "qualification_segment_key",
            label: "Qualification segment",
            type: "text",
            sentence: "qualification segment",
            section: "Qualification",
            placeholder: "Segment key (e.g. budget_question)",
        },
        {
            key: "qualification_answer_values",
            exclusions: ["not_in", "empty"],
            exclusionLabels: {
                in: "Has answers",
                not_in: "Lacks answers",
                empty: "No qualification yet",
            },
            label: "Qualification answers",
            type: "text",
            sentence: "qualification answer",
            section: "Qualification",
            placeholder: "Comma-separated answer values",
        },
    ],
    excludeFields: props.excludeFields,
    defaultValues: {},
});

export default createLeadFilterConfig;
