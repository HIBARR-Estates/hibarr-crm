import { ShowRuleSet } from "@/Types";

/** The 15 built-in modules a custom field can belong to (custom_field_groups row). */
export interface ModuleGroup {
    id: number;
    name: string;
    model: string;
}

export const FIELD_TYPES = [
    "text",
    "textarea",
    "number",
    "select",
    "multiselect",
    "radio",
    "checkbox",
    "date",
    "datetime",
    "email",
    "url",
    "phone",
    "file",
    "password",
    "country",
    "multiSelectCountry",
    "currency",
    "range",
    "currency_range",
    "repeatable",
] as const;

export type FieldType = (typeof FIELD_TYPES)[number];

export const FIELD_TYPE_LABELS: Record<string, string> = {
    text: "Text",
    textarea: "Text area",
    number: "Number",
    select: "Dropdown",
    multiselect: "Multi-select",
    radio: "Radio",
    checkbox: "Checkbox",
    date: "Date",
    datetime: "Date & time",
    email: "Email",
    url: "URL",
    mobile: "Phone",
    phone: "Phone",
    file: "File",
    repeatable: "Repeatable",
    password: "Password",
    country: "Country",
    multiSelectCountry: "Multi-select country",
    currency: "Currency",
    range: "Range",
    currency_range: "Currency range",
};

/** Types that store a list of option strings in `values`. */
export const OPTION_VALUE_TYPES = ["select", "multiselect", "radio", "checkbox"] as const;

/** The settings-page shape of a custom field — see CustomField::toAdminArray(). */
export interface SettingsField {
    id: number;
    custom_field_group_id: number;
    module: string;
    label: string;
    name: string;
    type: string;
    values: string[];
    required: "yes" | "no";
    export: boolean;
    visible: boolean;
    custom_field_category_id: number | null;
    category_name: string | null;
    display_order: number;
    linked_field_id: number | null;
    display_config: Record<string, unknown> | null;
    /** FILE fields on the Lead module only — whether this field's slot may appear on the lead page / a matching deal page. Default true. */
    show_in_lead: boolean;
    show_in_deal: boolean;
    show_rule_set: ShowRuleSet | null;
}

/** The settings-page shape of a category — see CustomFieldSettingsController::index(). */
export interface SettingsCategory {
    id: number;
    name: string;
    custom_field_group_id: number;
    module: string;
    order: number;
}

export interface FieldDraft {
    module: number | "";
    label: string;
    type: string;
    category: number | "";
    required: "yes" | "no";
    visible: boolean;
    export: boolean;
    display_order: number;
    values: string[];
    show_in_lead: boolean;
    show_in_deal: boolean;
    /** Repeatable only: the field each item is linked to. */
    linked_field_id: number | "";
    /** Repeatable only: the per-item schema sent as `value` when a field becomes repeatable. */
    schema: RepeatableSchemaRow[];
}

export interface RepeatableSchemaRow {
    key: string;
    label: string;
    type: string;
}

export interface CategoryDraft {
    name: string;
    custom_field_group_id: number | "";
    /** "" (not 0) for a new category — lets CustomFieldCategoryController::store() compute the append position. */
    order: number | "";
}

export function fieldHasRule(field: SettingsField): boolean {
    const rs = field.show_rule_set;
    if (!rs || !rs.enabled) return false;
    const groups = rs.groups?.length ? rs.groups : rs.group ? [rs.group] : [];
    return groups.some((g) => (g.criteria?.length ?? 0) > 0);
}

/** A built-in lead/deal field a custom field can be mapped into — see DefinedFieldRegistry. */
export interface DefinedField {
    key: string;
    label: string;
    kind: "string" | "date" | "int" | "bool" | "languages" | "amount";
    /** Model class the field belongs to, matching ModuleGroup.model. */
    model: string;
    /** Financial assessment lines (kind "amount"): the line type's own defaults. */
    defaults?: { frequency: string | null; certainty: string | null };
}

/** What the mapping dialog offers for a financial assessment target; null while the feature is off. */
export interface AssessmentOptions {
    currencies: string[];
    frequencies: string[];
    certainties: string[];
    reporting_currency: string;
}

/** What migrated amounts are stored with (an amount value carries no currency, frequency or certainty). */
export interface AssessmentTargetOptions {
    currency: string;
    frequency: string;
    certainty: string;
}

export type MappingTarget = { type: "custom"; id: number } | { type: "defined"; key: string };

export interface MappingOptions {
    conflict: "skip" | "overwrite";
    add_missing_options: boolean;
    delete_source_values: boolean;
    delete_source_field: boolean;
    allow_loss: boolean;
    /** Only for a financial assessment target. */
    assessment?: AssessmentTargetOptions;
}

/** Result of a mapping dry run / apply — see CustomFieldMappingService::newReport(). */
export interface MappingReport {
    dry_run: boolean;
    source_total: number;
    mapped: number;
    unchanged: number;
    skipped_conflict: number;
    skipped_incompatible: number;
    skipped_locked: number;
    no_target_record: number;
    superseded: number;
    added_options: string[];
    incompatible_samples: { record_id: number; value: string; reason: string }[];
    deleted_values: number;
    deleted_field: boolean;
    will_delete_values: boolean;
    will_delete_field: boolean;
    blocked_delete: boolean;
}

/** Types that can't take part in a mapping at all. */
export const UNMAPPABLE_TYPES = ["password", "repeatable"] as const;

/** Mirrors CustomFieldValueConverter::typesCompatible() — only used to hide hopeless targets. */
export function typesCompatible(sourceType: string, targetType: string): boolean {
    if ((UNMAPPABLE_TYPES as readonly string[]).includes(sourceType) || (UNMAPPABLE_TYPES as readonly string[]).includes(targetType)) {
        return false;
    }
    const sameOnly = (type: string) => !["text", "textarea", "email", "url", "phone", "mobile", "select", "radio", "multiselect", "checkbox", "number", "date", "datetime"].includes(type);
    if (sameOnly(sourceType) || sameOnly(targetType)) return sourceType === targetType;
    return true;
}
