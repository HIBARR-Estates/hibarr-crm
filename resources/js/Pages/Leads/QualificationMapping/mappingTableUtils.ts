import type { CSSProperties } from "react";
import type { Segment } from "@/Types/qualification";
import type { LeadFieldOption } from "@/Features/Leads/QualificationMapping/mappingApi";

/**
 * MenuSelect treats `width` as a max-width and stays inline-flex, so a bare
 * select shrinks to its label instead of filling its column. `fullWidth` makes
 * it fill but also switches on the 44px modal-input sizing — these bring it
 * back to the compact 32px control the table rows need.
 */
export const SELECT_TRIGGER: CSSProperties = {
    minHeight: 32,
    padding: "6px 10px",
    fontSize: 13,
    fontWeight: 500,
};

/** Distinct script options with a target, not raw map entries (see expandOptionMap). */
export function countMappedOptions(
    segment: Segment,
    optionMap: Record<string, string>,
): number {
    return (segment.options ?? []).filter(
        (option) => optionMap[option.key] || optionMap[option.id],
    ).length;
}

/**
 * An answer stores either the option's `key` or its `id` (see
 * mapOptionIdsToStoredValues / matchOptionByStoredValue), so the saved map
 * carries both — the server-side writer resolves by plain lookup.
 *
 * With every option left empty the map keeps blank targets: for deals, no map at all means "use the labels".
 */
export function expandOptionMap(
    segment: Segment,
    byKey: Record<string, string>,
): Record<string, string> {
    const expanded: Record<string, string> = {};
    const noneMapped = !Object.values(byKey).some(Boolean);
    for (const option of segment.options ?? []) {
        const target = byKey[option.key] ?? "";
        if (!target && !noneMapped) continue;
        expanded[option.key] = target;
        if (option.id && option.id !== option.key) expanded[option.id] = target;
    }
    return expanded;
}

/** A mapped choice question with no option targets writes nothing, or only labels that happen to match. */
export function needsOptions(
    segment: Segment,
    field: LeadFieldOption | null | undefined,
    optionMap: Record<string, string>,
): boolean {
    return Boolean(field?.values.length && segment.options?.length) && !Object.values(optionMap).some(Boolean);
}
