import type { FilterOption } from "@/contexts/FilterContext";

export type BulkUpdateControl =
    | "pills"
    | "pills-single"
    | "temperature"
    | "checklist"
    | "checklist-single";

export type BulkUpdateValue =
    | string
    | number
    | boolean
    | Array<string | number>
    | null;

export interface BulkUpdateFieldDef {
    /** Also the field name sent in `fields[]`, which the backend switches on. */
    key: string;
    label: string;
    section: string;
    control: BulkUpdateControl;
    /** Allow explicitly clearing this field (null / empty). */
    clearable: boolean;
    /** Shown under the field label, e.g. "Replaces existing categories". */
    hint?: string;
    /**
     * Caveat(s) surfaced in the pre-action confirmation when this field is set.
     * An array renders one bullet per entry — use it when a field carries two
     * unrelated consequences (e.g. edit semantics *and* an access change).
     */
    confirmNote?: string | string[];
    options: FilterOption[];
    /**
     * Optional "how to apply" choice (e.g. Add / Remove / Replace). The chosen mode is
     * handed to toPayload() and its confirmNote (when set) replaces the field's own.
     */
    modes?: Array<{ value: string; label: string; confirmNote?: string | string[] }>;
    defaultMode?: string;
    /** Overrides the default "has a value or is clearable" readiness (mode-dependent fields). */
    isReady?: (value: BulkUpdateValue, mode: string | undefined) => boolean;
    /** Search box placeholder for checklist controls (default "Search people…"). */
    searchPlaceholder?: string;
    /** Request body fragment for the drafted value. */
    toPayload: (
        value: BulkUpdateValue,
        mode?: string,
    ) => Record<string, unknown>;
}

export function asArray(value: BulkUpdateValue): Array<string | number> {
    if (value == null || value === false) return [];
    if (Array.isArray(value)) return value;
    return [value as string | number];
}

export function groupBulkUpdateFieldsBySection(
    fields: BulkUpdateFieldDef[],
): Array<{ name: string; fields: BulkUpdateFieldDef[] }> {
    const grouped = new Map<string, BulkUpdateFieldDef[]>();
    for (const field of fields) {
        if (!grouped.has(field.section)) grouped.set(field.section, []);
        grouped.get(field.section)!.push(field);
    }
    return Array.from(grouped.entries()).map(([name, sectionFields]) => ({
        name,
        fields: sectionFields,
    }));
}
