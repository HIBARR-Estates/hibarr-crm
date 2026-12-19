import { Automation } from "../types";

/**
 * The one order automations are listed in, wherever the list is built: highest priority first (the
 * order they run in), then name, then id so two automations with the same name never swap places.
 * Mirrors DealAutomation::scopeListOrder() server-side. Applied in the workspace context on every
 * read, so a create, edit or toggle can never leave a row in a different spot than a reload would.
 */
export function compareAutomations(a: Automation, b: Automation): number {
    if (a.priority !== b.priority) return b.priority - a.priority;

    const byName = a.name.localeCompare(b.name, undefined, { sensitivity: "base", numeric: true });
    if (byName !== 0) return byName;

    return a.id - b.id;
}

export function sortAutomations(automations: Automation[]): Automation[] {
    return [...automations].sort(compareAutomations);
}
